<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Writes append-only audit rows. Each row stores a SHA-256 hash that chains to
 * the previous row, so deletion or editing of history is detectable
 * (`php artisan lsit:audit-verify`). Secrets are redacted before storage.
 */
class AuditLogger
{
    private const REDACT = ['password', 'token', 'secret', 'remember', 'authorization', 'cookie'];

    /**
     * @param array{actor?:int|null, company_id?:int|null, branch_id?:int|null, subject_type?:string|null, subject_id?:string|int|null, old?:array|null, new?:array|null} $context
     */
    public function record(string $action, array $context = []): AuditLog
    {
        $request = request();

        $row = [
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
            'actor_user_id' => array_key_exists('actor', $context) ? $context['actor'] : Auth::id(),
            'company_id' => $context['company_id'] ?? null,
            'branch_id' => $context['branch_id'] ?? null,
            'action' => $action,
            'subject_type' => $context['subject_type'] ?? null,
            'subject_id' => isset($context['subject_id']) ? (string) $context['subject_id'] : null,
            'old_values' => $this->redact($context['old'] ?? null),
            'new_values' => $this->redact($context['new'] ?? null),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'request_id' => $request?->attributes->get('request_id'),
        ];

        return DB::transaction(function () use ($row) {
            $previous = AuditLog::query()->orderByDesc('id')->lockForUpdate()->value('row_hash');
            $row['prev_hash'] = $previous;
            $row['row_hash'] = $this->hash($previous, $row);

            return AuditLog::query()->create($row);
        });
    }

    /** Returns the id of the first row whose chain is broken, or null when intact. */
    public function verify(): ?int
    {
        $previous = null;
        foreach (AuditLog::query()->orderBy('id')->cursor() as $log) {
            $row = [
                'occurred_at' => $log->occurred_at->utc()->format('Y-m-d H:i:s'),
                'actor_user_id' => $log->actor_user_id,
                'company_id' => $log->company_id,
                'branch_id' => $log->branch_id,
                'action' => $log->action,
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'ip_address' => $log->ip_address,
                'request_id' => $log->request_id,
            ];
            if ($log->prev_hash !== $previous || $log->row_hash !== $this->hash($previous, $row)) {
                return $log->id;
            }
            $previous = $log->row_hash;
        }

        return null;
    }

    private function hash(?string $previous, array $row): string
    {
        $payload = [
            $row['occurred_at'], $row['actor_user_id'], $row['company_id'], $row['branch_id'],
            $row['action'], $row['subject_type'], $row['subject_id'],
            $this->canonical($row['old_values']), $this->canonical($row['new_values']),
            $row['ip_address'], $row['request_id'],
        ];

        return hash('sha256', ($previous ?? '').'|'.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => $this->canonical($v), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach ($values as $key => $value) {
            if (is_string($key) && collect(self::REDACT)->contains(fn ($needle) => str_contains(strtolower($key), $needle))) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
