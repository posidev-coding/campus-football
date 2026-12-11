<?php

namespace Database\Factories;

use App\Models\MemberMessage;
use App\Models\User;
use App\Support\MemberMessages;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberMessage>
 */
class MemberMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            // Pinned to the shared fixture's season, never drawn at random:
            // a ledger row for some other year claims nothing a test asks about.
            'message' => MemberMessages::SEASON_WRAP.':2026',
            'created_at' => now(),
        ];
    }

    public function bowlInvite(): static
    {
        return $this->state(['message' => MemberMessages::BOWL_INVITE.':2026']);
    }
}
