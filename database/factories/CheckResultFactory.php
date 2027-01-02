<?php

namespace Database\Factories;

use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\CheckRun;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;

/**
 * @extends Factory<CheckResult>
 */
class CheckResultFactory extends Factory
{
    protected $model = CheckResult::class;

    public function definition(): array
    {
        $now = now();

        return [
            'check_run_id' => CheckRun::factory()->completed(),
            'endpoint_id' => function (array $attributes): int {
                $run = $attributes['check_run_id'];

                if ($run instanceof Collection) {
                    $run = $run->first();
                }

                if ($run instanceof CheckRun) {
                    return $run->endpoint_id;
                }

                if (is_int($run) || is_string($run)) {
                    return CheckRun::query()->findOrFail($run)->endpoint_id;
                }

                throw new RuntimeException('Unable to resolve the check run for the result factory.');
            },
            'observed_at' => $now,
            'contacted_ip' => '93.184.216.34',
            'network_outcome' => NetworkOutcome::Ok,
            'verification_outcome' => VerificationOutcome::Verified,
            'observation_outcome' => ObservationOutcome::Captured,
            'error_category' => null,
            'safe_error_message' => null,
            'leaf_fingerprint_sha256' => hash('sha256', 'leaf-'.fake()->unique()->uuid()),
            'previous_leaf_fingerprint_sha256' => null,
            'certificate_changed' => false,
            'subject' => 'CN=example.com',
            'issuer' => 'CN=Test CA',
            'serial' => strtoupper(bin2hex(random_bytes(8))),
            'san_dns_names' => ['example.com'],
            'valid_from' => $now->subDays(10),
            'valid_until' => $now->addDays(60),
            'tls_protocol' => 'TLSv1.3',
            'chain_details' => null,
            'created_at' => $now,
        ];
    }

    /**
     * A verified, currently valid leaf expiring in the given seconds from now.
     */
    public function expiringInSeconds(int $seconds, ?string $fingerprint = null): static
    {
        return $this->state(fn () => [
            'verification_outcome' => VerificationOutcome::Verified,
            'observation_outcome' => ObservationOutcome::Captured,
            'network_outcome' => NetworkOutcome::Ok,
            'leaf_fingerprint_sha256' => $fingerprint ?? hash('sha256', fake()->unique()->uuid()),
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->addSeconds($seconds),
        ]);
    }

    public function expired(?string $fingerprint = null): static
    {
        return $this->state(fn () => [
            'verification_outcome' => VerificationOutcome::Failed,
            'observation_outcome' => ObservationOutcome::Captured,
            'network_outcome' => NetworkOutcome::Ok,
            'error_category' => 'verification_failed',
            'leaf_fingerprint_sha256' => $fingerprint ?? hash('sha256', fake()->unique()->uuid()),
            'valid_from' => now()->subDays(30),
            'valid_until' => now()->subDay(),
        ]);
    }

    public function notYetValid(?string $fingerprint = null): static
    {
        return $this->state(fn () => [
            'verification_outcome' => VerificationOutcome::Failed,
            'observation_outcome' => ObservationOutcome::Captured,
            'network_outcome' => NetworkOutcome::Ok,
            'error_category' => 'verification_failed',
            'leaf_fingerprint_sha256' => $fingerprint ?? hash('sha256', fake()->unique()->uuid()),
            'valid_from' => now()->addDay(),
            'valid_until' => now()->addDays(60),
        ]);
    }

    public function invalid(?string $fingerprint = null): static
    {
        return $this->state(fn () => [
            'verification_outcome' => VerificationOutcome::Failed,
            'observation_outcome' => ObservationOutcome::Captured,
            'network_outcome' => NetworkOutcome::Ok,
            'error_category' => 'verification_failed',
            'leaf_fingerprint_sha256' => $fingerprint ?? hash('sha256', fake()->unique()->uuid()),
            'valid_from' => now()->subDays(1),
            'valid_until' => now()->addDays(60),
        ]);
    }

    public function checkFailed(string $category = 'dns_failed'): static
    {
        return $this->state(fn () => [
            'network_outcome' => $category === 'dns_failed' ? NetworkOutcome::DnsFailed : NetworkOutcome::Internal,
            'verification_outcome' => VerificationOutcome::NotAttempted,
            'observation_outcome' => ObservationOutcome::NotAttempted,
            'error_category' => $category,
            'safe_error_message' => 'Simulated failure.',
            'leaf_fingerprint_sha256' => null,
            'subject' => null,
            'issuer' => null,
            'serial' => null,
            'san_dns_names' => [],
            'valid_from' => null,
            'valid_until' => null,
            'tls_protocol' => null,
            'contacted_ip' => null,
        ]);
    }

    public function inconsistent(): static
    {
        return $this->state(fn () => [
            'verification_outcome' => VerificationOutcome::Failed,
            'observation_outcome' => ObservationOutcome::Inconsistent,
            'network_outcome' => NetworkOutcome::Ok,
            'error_category' => 'fingerprint_mismatch',
            'safe_error_message' => 'The two handshakes returned different certificates.',
        ]);
    }
}
