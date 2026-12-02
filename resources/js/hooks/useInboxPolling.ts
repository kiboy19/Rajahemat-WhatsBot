import { useEffect, useRef } from 'react';
import { router } from '@inertiajs/react';

export function useInboxPolling(onlyProps: string[], intervalMs = 4000, paused = false): void {
    const inFlightRef = useRef(false);

    useEffect(() => {
        if (paused) {
            return;
        }

        const tick = () => {
            if (document.visibilityState !== 'visible' || inFlightRef.current) {
                return;
            }

            inFlightRef.current = true;
            router.reload({
                only: onlyProps,
                onFinish: () => {
                    inFlightRef.current = false;
                },
            });
        };

        const timer = window.setInterval(tick, intervalMs);
        return () => window.clearInterval(timer);
    }, [intervalMs, paused, onlyProps.join(',')]);
}
