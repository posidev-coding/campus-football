<?php

namespace App\Models;

use Database\Factories\MemberMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member has been sent one one-off message: the season's thank-you or
 * the bowl opening (bowl-pickem.md, slice 7).
 *
 * Written once, by App\Support\MemberMessages::claim(), BEFORE the send is
 * queued. The unique index on (user_id, message) is the whole guarantee: a
 * second run of the same command finds the row and sends that reader
 * nothing. Nothing else reads it.
 */
#[Fillable(['user_id', 'message', 'created_at'])]
class MemberMessage extends Model
{
    /** @use HasFactory<MemberMessageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
