<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Support\Logger;

/**
 * Per-key attempt counter behind both rate limiters. Every read-modify-write
 * runs under one exclusive lock, and an attempt whose outcome is not known yet
 * holds a slot ("pending") so that parallel attempts count while they run. A
 * pending slot is released by settle(); one left behind by a process that died
 * expires after PENDING_MAX_SEC, or after the window when that is longer.
 *
 * Reads the formats written by earlier versions: {"attempts": [ts, ...]} and a
 * plain [ts, ...] list.
 *
 * @phpstan-type LedgerState array{attempts: list<int>, pending: array<string, int>}
 */
final class AttemptLedger
{
    /** Longer than any handler may run (public/index.php allows 600 seconds). */
    public const PENDING_MAX_SEC = 900;

    public function __construct(private readonly int $maxAttempts, private readonly int $windowSec)
    {
    }

    /**
     * Take a slot for an attempt that is about to run. Returns its id (to pass
     * to settle()) or, when the window is full, the seconds until a slot frees.
     */
    public function reserve(string $file, int $now): string|int
    {
        $id = bin2hex(random_bytes(8));
        $retryAfter = $this->admit($file, $now, static function (array $state) use ($id, $now): array {
            $state['pending'][$id] = $now;
            return $state;
        });

        return $retryAfter ?? $id;
    }

    /**
     * Count the request itself, whatever its outcome. Returns null when it is
     * admitted, otherwise the seconds until a slot frees.
     */
    public function hit(string $file, int $now): ?int
    {
        return $this->admit($file, $now, static function (array $state) use ($now): array {
            $state['attempts'][] = $now;
            return $state;
        });
    }

    /** Seconds until a slot frees, or null while there is room. Records nothing. */
    public function retryAfter(string $file, int $now): ?int
    {
        $raw = $this->read($file);
        return $raw === '' ? null : $this->wait($this->decode($raw, $now), $now);
    }

    /**
     * Close a reservation: true = success (earlier failures are forgiven),
     * false = failure (recorded), null = neither (the slot is given back).
     * Attempts still running in other processes keep their slots.
     */
    public function settle(string $file, ?string $id, ?bool $success, int $now): void
    {
        $this->update($file, $now, static function (array $state) use ($id, $success, $now): array {
            if ($id !== null) {
                unset($state['pending'][$id]);
            }
            if ($success === true) {
                $state['attempts'] = [];
            } elseif ($success === false) {
                $state['attempts'][] = $now;
            }
            return $state;
        });
    }

    /** @param callable(LedgerState): LedgerState $take */
    private function admit(string $file, int $now, callable $take): ?int
    {
        $retryAfter = null;
        $this->update($file, $now, function (array $state) use ($now, $take, &$retryAfter): ?array {
            $retryAfter = $this->wait($state, $now);
            return $retryAfter === null ? $take($state) : null;
        });

        return $retryAfter;
    }

    /** @param LedgerState $state */
    private function wait(array $state, int $now): ?int
    {
        $expiries = [
            ...array_map(fn (int $ts): int => $ts + $this->windowSec, $state['attempts']),
            ...array_map(fn (int $ts): int => $ts + $this->pendingSec(), array_values($state['pending'])),
        ];
        if (count($expiries) < $this->maxAttempts) {
            return null;
        }

        return $expiries === [] ? $this->windowSec : max(1, min($expiries) - $now);
    }

    private function pendingSec(): int
    {
        return max($this->windowSec, self::PENDING_MAX_SEC);
    }

    /** @param callable(LedgerState): ?LedgerState $modifier null = leave the counter as it is */
    private function update(string $file, int $now, callable $modifier): void
    {
        $fp = $this->open($file);
        if ($fp === null) {
            // Unwritable storage must not take the site down, but a full
            // counter that can still be read keeps rejecting.
            Logger::warning('Rate limiter: cannot write the attempt counter', ['file' => $file], 'security');
            $modifier($this->decode($this->read($file), $now));
            return;
        }

        try {
            $raw = (string) stream_get_contents($fp);
            $state = $modifier($this->decode($raw, $now));
            if ($state === null) {
                return;
            }
            if ($state['attempts'] === [] && $state['pending'] === []) {
                // Removed while still locked; open() makes the waiters notice.
                @unlink($file);
                return;
            }
            if (!$this->overwrite($fp, (string) json_encode($state + ['last_updated' => $now]), $raw)) {
                Logger::warning('Rate limiter: cannot write the attempt counter', ['file' => $file], 'security');
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Replace $old with $new without ever emptying the file first. When the
     * disk takes only part of $new, $old goes back: its blocks are already
     * allocated, so it fits.
     *
     * @param resource $fp
     */
    private function overwrite($fp, string $new, string $old): bool
    {
        rewind($fp);
        // Trailing spaces hide the rest of a longer old value until the truncate.
        $padded = str_pad($new, strlen($old));
        $written = @fwrite($fp, $padded) === strlen($padded) && fflush($fp);
        if (!$written) {
            rewind($fp);
            @fwrite($fp, $old);
            fflush($fp);
        }
        ftruncate($fp, strlen($written ? $new : $old));

        return $written;
    }

    private function read(string $file): string
    {
        $fp = is_file($file) ? @fopen($file, 'r') : false;
        if ($fp === false) {
            return '';
        }
        flock($fp, LOCK_SH);
        $raw = (string) stream_get_contents($fp);
        fclose($fp);

        return $raw;
    }

    /** @return resource|null */
    private function open(string $file)
    {
        for ($try = 0; $try < 50; $try++) {
            $fp = @fopen($file, 'c+');
            if ($fp === false) {
                return null;
            }
            flock($fp, LOCK_EX);
            // While this process waited, the previous holder may have deleted
            // the file: a write to the orphaned inode would be lost.
            clearstatcache(true, $file);
            $current = @stat($file);
            $opened = fstat($fp);
            if ($current !== false && $opened !== false && $current['ino'] === $opened['ino']) {
                return $fp;
            }
            fclose($fp);
        }

        return null;
    }

    /** @return LedgerState */
    private function decode(string $raw, int $now): array
    {
        $data = $raw === '' ? [] : json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        $attempts = array_is_list($data) ? $data : ($data['attempts'] ?? []);
        $pending = array_is_list($data) ? [] : ($data['pending'] ?? []);
        $live = static fn (mixed $entries, int $maxAge): array => array_map(intval(...), array_filter(
            is_array($entries) ? $entries : [],
            static fn (mixed $ts): bool => is_numeric($ts) && $now - (int) $ts < $maxAge
        ));

        return [
            'attempts' => array_values($live($attempts, $this->windowSec)),
            'pending' => $live($pending, $this->pendingSec()),
        ];
    }
}
