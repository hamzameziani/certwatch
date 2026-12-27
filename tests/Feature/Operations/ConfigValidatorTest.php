<?php

namespace Tests\Feature\Operations;

use App\Exceptions\InvalidConfigurationException;
use App\Services\Operations\ConfigValidator;
use Tests\TestCase;

class ConfigValidatorTest extends TestCase
{
    private function validator(): ConfigValidator
    {
        return app(ConfigValidator::class);
    }

    private function assertErrorContains(string $needle): void
    {
        $errors = $this->validator()->errors();

        $this->assertNotEmpty($errors, 'Expected at least one configuration error.');

        $matched = false;

        foreach ($errors as $error) {
            if (str_contains($error, $needle)) {
                $matched = true;
                break;
            }
        }

        $this->assertTrue($matched, sprintf('Expected an error containing "%s"; got: %s', $needle, implode(' | ', $errors)));
    }

    public function test_default_configuration_is_valid(): void
    {
        $this->assertSame([], $this->validator()->errors());
        $this->validator()->assertValid();
    }

    public function test_empty_allowed_ports_is_rejected(): void
    {
        config()->set('certwatch.allowed_ports', []);

        $this->assertErrorContains('CERTWATCH_ALLOWED_PORTS');
    }

    public function test_invalid_port_is_rejected(): void
    {
        config()->set('certwatch.allowed_ports', [443, 70000]);

        $this->assertErrorContains('invalid port');
    }

    public function test_default_interval_must_be_one_of_the_configured_intervals(): void
    {
        config()->set('certwatch.default_interval', 45);

        $this->assertErrorContains('CERTWATCH_DEFAULT_INTERVAL');
    }

    public function test_default_thresholds_must_be_positive_and_within_limits(): void
    {
        config()->set('certwatch.default_thresholds', [0, 30]);

        $this->assertErrorContains('positive integers');

        config()->set('certwatch.default_thresholds', [30, 400]);
        config()->set('certwatch.max_threshold_days', 365);

        $this->assertErrorContains('CERTWATCH_MAX_THRESHOLD_DAYS');
    }

    public function test_default_thresholds_count_must_respect_max_thresholds(): void
    {
        config()->set('certwatch.max_thresholds', 2);

        $this->assertErrorContains('more thresholds than CERTWATCH_MAX_THRESHOLDS');
    }

    public function test_timeouts_must_be_bounded(): void
    {
        config()->set('certwatch.timeouts.connect', 0);

        $this->assertErrorContains('certwatch.timeouts.connect');

        config()->set('certwatch.timeouts.connect', 10);
        config()->set('certwatch.timeouts.tls', 61);

        $this->assertErrorContains('certwatch.timeouts.tls');
    }

    public function test_job_timeout_must_be_smaller_than_lease_and_retry_after(): void
    {
        config()->set('certwatch.job_timeout', 130);
        config()->set('certwatch.check_lease_seconds', 120);

        $errors = $this->validator()->errors();

        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'smaller than CERTWATCH_CHECK_LEASE_SECONDS')));
        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'smaller than the queue retry_after')));
    }

    public function test_verify_peer_cannot_be_disabled_in_production(): void
    {
        config()->set('certwatch.tls.verify_peer', false);
        $this->assertSame([], $this->validator()->errors(), 'Disabling verify_peer is allowed outside production for local testing.');

        $this->app['env'] = 'production';

        $this->assertErrorContains('CERTWATCH_VERIFY_PEER cannot be disabled in production');
    }

    public function test_missing_ca_bundle_is_rejected(): void
    {
        config()->set('certwatch.tls.ca_bundle', sys_get_temp_dir().'/definitely-missing-ca-bundle.pem');

        $this->assertErrorContains('CERTWATCH_CA_BUNDLE');
    }

    public function test_timezone_must_be_utc(): void
    {
        config()->set('app.timezone', 'Europe/Berlin');

        $this->assertErrorContains('APP_TIMEZONE must be UTC');
    }

    public function test_sqlite_is_rejected_as_default_database(): void
    {
        config()->set('database.default', 'sqlite');

        $this->assertErrorContains('PostgreSQL');
    }

    public function test_assert_valid_throws_with_all_errors(): void
    {
        config()->set('certwatch.allowed_ports', []);
        config()->set('app.timezone', 'America/New_York');

        try {
            $this->validator()->assertValid();
            $this->fail('Expected InvalidConfigurationException.');
        } catch (InvalidConfigurationException $e) {
            $this->assertGreaterThanOrEqual(2, count($e->errors));
            $this->assertStringContainsString('CertWatch configuration is invalid', $e->getMessage());
        }
    }
}
