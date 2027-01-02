<?php

namespace App\Mail;

use App\Enums\EndpointStatus;
use App\Enums\NotificationType;
use App\Models\AlertDelivery;
use App\Models\Endpoint;
use App\Services\Status\StatusEngine;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Owner-facing alert email generated from an immutable AlertDelivery intent.
 *
 * The recipient is always the verified account email of the endpoint owner.
 * The mail deliberately never claims inbox delivery or universal security.
 */
class AlertNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly AlertDelivery $delivery) {}

    public function envelope(): Envelope
    {
        $delivery = $this->delivery;
        $endpoint = $delivery->endpoint;
        $name = $endpoint?->displayName() ?? 'Monitored endpoint';

        $subject = match ($delivery->notification_type) {
            NotificationType::Threshold => sprintf('[CertWatch] %s expires within %d day%s', $name, (int) $delivery->threshold_days, (int) $delivery->threshold_days === 1 ? '' : 's'),
            NotificationType::Incident => sprintf('[CertWatch] Incident opened for %s', $name),
            NotificationType::Recovery => sprintf('[CertWatch] Recovered: %s', $name),
            NotificationType::CertificateChange => sprintf('[CertWatch] Certificate changed for %s', $name),
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $data = $this->buildData();

        return new Content(
            view: 'emails.alert',
            text: 'emails.alert-text',
            with: $data,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildData(): array
    {
        $delivery = $this->delivery;
        $endpoint = $delivery->endpoint;
        $result = $delivery->checkResult;
        $user = $delivery->user;

        $report = null;
        $status = null;

        if ($endpoint instanceof Endpoint && $result !== null) {
            $thresholds = $user?->ensureAlertPreference()->expiry_threshold_days ?? config('certwatch.default_thresholds', [30, 14, 7, 1]);
            $report = app(StatusEngine::class)->evaluate($endpoint, $result, $thresholds);
            $status = $report->status;
        }

        $formatUtc = static fn (?CarbonInterface $value): ?string => $value?->copy()->utc()->format('Y-m-d H:i:s \U\T\C');

        $headline = match ($delivery->notification_type) {
            NotificationType::Threshold => sprintf(
                'Certificate expires within %d day%s',
                (int) $delivery->threshold_days,
                (int) $delivery->threshold_days === 1 ? '' : 's',
            ),
            NotificationType::Incident => 'Certificate incident opened',
            NotificationType::Recovery => 'Certificate monitoring recovered',
            NotificationType::CertificateChange => 'Certificate presented by the endpoint changed',
        };

        $reason = match ($delivery->notification_type) {
            NotificationType::Threshold => sprintf(
                'A verified certificate check found %s remaining before expiry, which crosses your %d-day threshold.',
                $report?->remainingDays !== null ? $report->remainingDays.' day'.($report->remainingDays === 1 ? '' : 's') : 'an unknown number of days',
                (int) $delivery->threshold_days,
            ),
            NotificationType::Incident => sprintf(
                'The latest completed check reported the status "%s". %s',
                $status?->label() ?? 'Problem detected',
                $status?->explanation() ?? '',
            ),
            NotificationType::Recovery => sprintf(
                'A later completed check reported the verified status "%s", closing the open incident.',
                $status?->label() ?? 'Healthy',
            ),
            NotificationType::CertificateChange => sprintf(
                'A completed check observed a different leaf certificate than the previously recorded fingerprint. %s This may be a planned renewal or an unexpected replacement; review the endpoint if you did not expect it.',
                $result?->certificate_changed ? sprintf(
                    'New validity: %s to %s.',
                    $formatUtc($result->valid_from) ?? 'unknown',
                    $formatUtc($result->valid_until) ?? 'unknown',
                ) : '',
            ),
        };

        return [
            'delivery' => $delivery,
            'endpoint' => $endpoint,
            'result' => $result,
            'user' => $user,
            'status' => $status,
            'report' => $report,
            'headline' => $headline,
            'reason' => trim($reason),
            'endpointName' => $endpoint?->displayName() ?? 'Monitored endpoint',
            'target' => $endpoint?->target() ?? 'unknown target',
            'remainingText' => $report !== null ? app(StatusEngine::class)->formatRemainingDays($report->remainingSeconds) : 'Unknown',
            'statusLabel' => $status instanceof EndpointStatus ? $status->label() : 'Unknown',
            'validFrom' => $formatUtc($result?->valid_from),
            'validUntil' => $formatUtc($result?->valid_until),
            'observedAt' => $formatUtc($result?->observed_at),
            'fingerprint' => $result?->leaf_fingerprint_sha256,
            'previousFingerprint' => $result?->previous_leaf_fingerprint_sha256,
            'issuer' => $result?->issuer,
            'subject' => $result?->subject,
            'endpointUrl' => $endpoint !== null ? route('endpoints.show', $endpoint) : null,
            'preferencesUrl' => route('alerts.index'),
            'notificationType' => $delivery->notification_type,
            'deliveryId' => $delivery->id,
        ];
    }
}
