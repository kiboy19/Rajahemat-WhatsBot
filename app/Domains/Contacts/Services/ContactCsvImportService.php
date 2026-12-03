<?php

namespace App\Domains\Contacts\Services;

use App\Domains\Contacts\Data\CsvImportResult;
use App\Models\AuditLog;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactCsvImportService
{
    public function importFromString(
        User $actor,
        WhatsappAccount $account,
        string $csvContent,
        bool $markOptedIn = true,
        ?string $ipAddress = null,
    ): CsvImportResult {
        if (str_contains($csvContent, "\0")) {
            throw ValidationException::withMessages([
                'csv_file' => 'File CSV tidak valid (terdeteksi file biner). Gunakan file teks CSV UTF-8.',
            ]);
        }

        // Strip UTF-8 BOM if present
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;

        if (! mb_check_encoding($clean, 'UTF-8')) {
            $converted = mb_convert_encoding($clean, 'UTF-8', 'Windows-1252');
            if (! is_string($converted) || ! mb_check_encoding($converted, 'UTF-8')) {
                throw ValidationException::withMessages([
                    'csv_file' => 'Encoding file CSV tidak dapat dibaca. Simpan ulang sebagai CSV UTF-8.',
                ]);
            }
            $clean = $converted;
        }

        $trimmed = trim($clean);
        if ($trimmed === '') {
            return new CsvImportResult(0, 0, 0, 0, 0, []);
        }

        $firstLine = strtok($trimmed, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        // Stream-parse with fgetcsv so quoted multi-line CSV cells are preserved intact
        $rows = [];
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $trimmed);
        rewind($stream);
        while (($cols = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($cols === [null] || (count($cols) === 1 && trim((string) $cols[0]) === '')) {
                continue;
            }
            $rows[] = $cols;
        }
        fclose($stream);

        if ($rows === []) {
            return new CsvImportResult(0, 0, 0, 0, 0, []);
        }

        $headers = array_map(static fn ($h): string => strtolower(trim((string) $h)), $rows[0]);

        $phoneIdx = $this->findColumnIndex($headers, ['phone', 'phone_e164', 'nomor', 'no_hp', 'whatsapp', 'hp']);
        $nameIdx = $this->findColumnIndex($headers, ['display_name', 'name', 'nama']);
        $tagsIdx = $this->findColumnIndex($headers, ['tags', 'tag', 'label']);

        $startRow = 1;
        if ($phoneIdx === null) {
            // Headerless single-column or phone-first CSV fallback
            $phoneIdx = 0;
            $nameIdx = 1;
            $tagsIdx = 2;
            $startRow = 0;
        }

        $created = 0;
        $updated = 0;
        $optedInApplied = 0;
        $skippedOptedOut = 0;
        $invalidRows = 0;
        $rowErrors = [];
        $seenPhones = [];
        $parsedEntries = [];

        for ($i = $startRow; $i < count($rows); $i++) {
            $cols = $rows[$i];
            $rawPhone = (string) ($cols[$phoneIdx] ?? '');
            $phoneE164 = $this->normalizeIndonesianPhone($rawPhone);

            if ($phoneE164 === null) {
                $invalidRows++;
                if (count($rowErrors) < 20) {
                    $rowErrors[] = 'Baris '.($i + 1).': format nomor telepon tidak valid.';
                }
                continue;
            }

            if (isset($seenPhones[$phoneE164])) {
                continue;
            }
            $seenPhones[$phoneE164] = true;

            $displayName = $nameIdx !== null && isset($cols[$nameIdx]) ? trim((string) $cols[$nameIdx]) : '';
            $rawTags = $tagsIdx !== null && isset($cols[$tagsIdx]) ? trim((string) $cols[$tagsIdx]) : '';

            $parsedEntries[] = [
                'phone_e164' => $phoneE164,
                'chat_id' => ltrim($phoneE164, '+').'@c.us',
                'display_name' => $displayName !== '' ? mb_substr($displayName, 0, 120) : null,
                'tags' => $this->parseTags($rawTags),
            ];
        }

        DB::transaction(function () use (
            $actor,
            $account,
            $parsedEntries,
            $markOptedIn,
            &$created,
            &$updated,
            &$optedInApplied,
            &$skippedOptedOut,
            $invalidRows,
            $ipAddress,
        ): void {
            $now = now('UTC');

            foreach (array_chunk($parsedEntries, 200) as $chunk) {
                $phones = array_column($chunk, 'phone_e164');
                $chatIds = array_column($chunk, 'chat_id');

                $existingContacts = Contact::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where(static function ($q) use ($phones, $chatIds): void {
                        $q->whereIn('phone_e164', $phones)
                            ->orWhereIn('external_chat_id', $chatIds);
                    })
                    ->get();

                $byPhone = [];
                $byChat = [];
                foreach ($existingContacts as $ec) {
                    if ($ec->phone_e164 !== null) {
                        $byPhone[$ec->phone_e164] = $ec;
                    }
                    $byChat[$ec->external_chat_id] = $ec;
                }

                $existingConsents = ContactConsent::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->whereIn('contact_id', $existingContacts->pluck('id')->all())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('contact_id');

                foreach ($chunk as $entry) {
                    $contact = $byPhone[$entry['phone_e164']] ?? $byChat[$entry['chat_id']] ?? null;

                    if ($contact === null) {
                        $contact = Contact::create([
                            'whatsapp_account_id' => $account->id,
                            'external_chat_id' => $entry['chat_id'],
                            'phone_e164' => $entry['phone_e164'],
                            'display_name' => $entry['display_name'],
                            'tags' => $entry['tags'],
                        ]);
                        $created++;
                    } else {
                        $mergedTags = array_values(array_unique([...($contact->tags ?? []), ...$entry['tags']]));
                        $contact->update([
                            'phone_e164' => $contact->phone_e164 ?: $entry['phone_e164'],
                            'display_name' => $entry['display_name'] ?? $contact->display_name,
                            'tags' => $mergedTags,
                        ]);
                        $updated++;
                    }

                    if (! $markOptedIn) {
                        continue;
                    }

                    $consent = $existingConsents->get($contact->id);

                    // HARD COMPLIANCE GUARD: CSV import MUST NEVER flip opted_out back to opted_in!
                    if ($consent !== null && $consent->status === ContactConsent::STATUS_OPTED_OUT) {
                        $skippedOptedOut++;
                        continue;
                    }

                    if ($consent === null) {
                        $consent = ContactConsent::create([
                            'whatsapp_account_id' => $account->id,
                            'contact_id' => $contact->id,
                            'status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => ContactConsent::SOURCE_CSV_IMPORT,
                            'consented_at' => $now,
                            'updated_by_user_id' => $actor->id,
                        ]);
                        ConsentHistory::create([
                            'contact_consent_id' => $consent->id,
                            'previous_status' => ContactConsent::STATUS_UNKNOWN,
                            'new_status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => ContactConsent::SOURCE_CSV_IMPORT,
                            'actor_user_id' => $actor->id,
                            'note' => 'Diimpor via CSV dengan izin promosi.',
                            'created_at' => $now,
                        ]);
                        $optedInApplied++;
                    } elseif ($consent->status !== ContactConsent::STATUS_OPTED_IN) {
                        $prev = $consent->status;
                        $consent->update([
                            'status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => ContactConsent::SOURCE_CSV_IMPORT,
                            'consented_at' => $now,
                            'updated_by_user_id' => $actor->id,
                        ]);
                        ConsentHistory::create([
                            'contact_consent_id' => $consent->id,
                            'previous_status' => $prev,
                            'new_status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => ContactConsent::SOURCE_CSV_IMPORT,
                            'actor_user_id' => $actor->id,
                            'note' => 'Diimpor via CSV dengan izin promosi.',
                            'created_at' => $now,
                        ]);
                        $optedInApplied++;
                    }
                }
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'contacts.csv_imported',
                'subject_type' => WhatsappAccount::class,
                'subject_id' => $account->id,
                'metadata' => [
                    'created' => $created,
                    'updated' => $updated,
                    'opted_in_applied' => $optedInApplied,
                    'skipped_opted_out' => $skippedOptedOut,
                    'invalid_rows' => $invalidRows,
                ],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);
        });

        return new CsvImportResult(
            created: $created,
            updated: $updated,
            optedInApplied: $optedInApplied,
            skippedOptedOut: $skippedOptedOut,
            invalidRows: $invalidRows,
            rowErrors: $rowErrors,
        );
    }

    public function normalizeIndonesianPhone(string $raw): ?string
    {
        $cleaned = preg_replace('/[\s\-\(\)\.]+/', '', trim($raw)) ?? '';
        if ($cleaned === '') {
            return null;
        }

        if (str_starts_with($cleaned, '+')) {
            $digits = substr($cleaned, 1);
            if (! ctype_digit($digits)) {
                return null;
            }
            $normalized = '+'.$digits;
        } elseif (ctype_digit($cleaned)) {
            if (str_starts_with($cleaned, '0')) {
                $normalized = '+62'.substr($cleaned, 1);
            } elseif (str_starts_with($cleaned, '62')) {
                $normalized = '+'.$cleaned;
            } elseif (preg_match('/^8[1-9]\d{7,11}$/', $cleaned) === 1) {
                // Excel frequently strips leading 0 from Indonesian mobile numbers (e.g., 81234567890)
                $normalized = '+62'.$cleaned;
            } else {
                $normalized = '+'.$cleaned;
            }
        } else {
            return null;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $normalized) === 1 ? $normalized : null;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $candidates
     */
    private function findColumnIndex(array $headers, array $candidates): ?int
    {
        foreach ($headers as $idx => $name) {
            if (in_array($name, $candidates, true)) {
                return $idx;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseTags(string $rawTags): array
    {
        if ($rawTags === '') {
            return [];
        }

        $parts = preg_split('/[|,]+/', $rawTags) ?: [];
        $tags = [];
        foreach ($parts as $p) {
            $t = mb_strtolower(trim($p));
            if ($t !== '') {
                $tags[] = mb_substr($t, 0, 50);
            }
        }

        return array_values(array_unique($tags));
    }
}
