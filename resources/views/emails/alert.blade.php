<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $headline }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f4ef;color:#1e293b;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;line-height:1.55;">
    <div style="max-width:600px;margin:0 auto;padding:24px 16px;">
        <div style="background-color:#ffffff;border:1px solid #e2ded5;border-radius:10px;padding:24px;">
            <p style="margin:0 0 4px;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:#0f766e;font-weight:600;">CertWatch alert</p>
            <h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;color:#0f172a;">{{ $headline }}</h1>

            <p style="margin:0 0 16px;">{{ $reason }}</p>

            <table role="presentation" style="width:100%;border-collapse:collapse;margin:0 0 16px;font-size:14px;">
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;width:38%;vertical-align:top;">Endpoint</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $endpointName }}<br><span style="color:#475569;">{{ $target }}</span></td>
                </tr>
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Current status</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $statusLabel }}@if ($report?->stale) <strong>(stale result)</strong>@endif</td>
                </tr>
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Time remaining</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $remainingText }}</td>
                </tr>
                @if ($validUntil)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Valid until</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $validUntil }}</td>
                </tr>
                @endif
                @if ($validFrom)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Valid from</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $validFrom }}</td>
                </tr>
                @endif
                @if ($observedAt)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Check observed</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $observedAt }}</td>
                </tr>
                @endif
                @if ($issuer)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Issuer</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $issuer }}</td>
                </tr>
                @endif
                @if ($subject)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Subject</th>
                    <td style="padding:6px 0;vertical-align:top;">{{ $subject }}</td>
                </tr>
                @endif
                @if ($fingerprint)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">SHA-256 fingerprint</th>
                    <td style="padding:6px 0;vertical-align:top;word-break:break-all;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;">{{ $fingerprint }}</td>
                </tr>
                @endif
                @if ($previousFingerprint)
                <tr>
                    <th scope="row" style="text-align:left;padding:6px 8px 6px 0;color:#475569;font-weight:600;vertical-align:top;">Previous fingerprint</th>
                    <td style="padding:6px 0;vertical-align:top;word-break:break-all;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;">{{ $previousFingerprint }}</td>
                </tr>
                @endif
            </table>

            @if ($endpointUrl)
            <p style="margin:0 0 16px;">
                <a href="{{ $endpointUrl }}" style="display:inline-block;background-color:#0f766e;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:6px;font-weight:600;font-size:14px;">View endpoint details</a>
            </p>
            @endif

            <p style="margin:0;font-size:12px;color:#475569;border-top:1px solid #e2ded5;padding-top:12px;">
                This alert was generated by CertWatch for {{ $user?->email ?? 'the account owner' }}. All times are UTC.
                CertWatch observes the certificate presented by the address contacted during a check; it does not check revocation, every server address, or guarantee that a certificate is universally secure.
                You can change alert thresholds or turn incident, recovery and certificate-change emails on or off in <a href="{{ $preferencesUrl }}" style="color:#0f766e;">alert preferences</a>.
            </p>
        </div>
        <p style="margin:12px 4px 0;font-size:11px;color:#64748b;">
            Delivery record #{{ $deliveryId }} · {{ $notificationType->label() }} · SMTP acceptance is not proof of inbox delivery.
        </p>
    </div>
</body>
</html>
