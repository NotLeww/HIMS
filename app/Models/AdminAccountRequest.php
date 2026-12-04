<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminAccountRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROVISIONED = 'provisioned';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROVISIONED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'request_number',
        'first_name',
        'middle_name',
        'surname',
        'email',
        'department',
        'role',
        'justification',
        'status',
        'requested_by_user_id',
        'provisioned_user_id',
        'sas_user_id',
        'reviewed_by_name',
        'rejection_reason',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function provisionedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provisioned_user_id');
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name,
            $this->middle_name,
            $this->surname,
        ], static fn (?string $part): bool => filled($part))));
    }

    public function roleLabel(): string
    {
        return UserRole::tryFrom((string) $this->role)?->label() ?? (string) $this->role;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Pending Admin Sync',
            self::STATUS_PROVISIONED => 'Provisioned',
            self::STATUS_REJECTED => 'Rejected',
            self::STATUS_CANCELLED => 'Cancelled',
            default => ucfirst((string) $this->status),
        };
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public static function generateRequestNumber(): string
    {
        $prefix = 'AR-'.now()->format('Ymd').'-';
        $latest = self::query()
            ->where('request_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('request_number');

        $next = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $next = ((int) $matches[1]) + 1;
        }

        do {
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while (self::query()->where('request_number', $candidate)->exists());

        return $candidate;
    }
}
