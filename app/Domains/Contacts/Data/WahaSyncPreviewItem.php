<?php

namespace App\Domains\Contacts\Data;

readonly class WahaSyncPreviewItem
{
    /**
     * @param  list<string>  $sourceTags
     */
    public function __construct(
        public string $key,
        public string $phoneE164,
        public string $chatId,
        public ?string $externalLid,
        public ?string $displayName,
        public array $sourceTags,
        public string $matchStatus,
        public bool $defaultSelected,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'phone_e164' => $this->phoneE164,
            'chat_id' => $this->chatId,
            'external_lid' => $this->externalLid,
            'display_name' => $this->displayName,
            'source_tags' => $this->sourceTags,
            'match_status' => $this->matchStatus,
            'default_selected' => $this->defaultSelected,
        ];
    }
}
