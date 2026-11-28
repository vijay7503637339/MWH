<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/api.php';
require_once __DIR__ . '/../config/security.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Method not allowed'], 405);
}

$input = jsonInput();
$deliveryRef = strtolower(trim((string)($input['delivery_ref'] ?? '')));
if (!preg_match('/^[a-f0-9]{64}$/', $deliveryRef)) {
    respond(['success' => false, 'message' => 'A valid delivery reference is required'], 422);
}

try {
    $lookup = $pdo->prepare(
        "SELECT id, mobile, provider_message_id, provider_delivery_status, provider_delivery_time
         FROM otp_codes
         WHERE purpose = 'signup' AND delivery_ref_hash = ?
         ORDER BY id DESC
         LIMIT 1"
    );
    $lookup->execute([hash('sha256', $deliveryRef)]);
    $otpRow = $lookup->fetch(PDO::FETCH_ASSOC);

    if (!$otpRow || empty($otpRow['provider_message_id'])) {
        respond(['success' => false, 'message' => 'Delivery reference not found'], 404);
    }

    $endpointParts = parse_url(MWH_PING4SMS_ENDPOINT);
    if (
        !is_array($endpointParts) ||
        strtolower((string)($endpointParts['scheme'] ?? '')) !== 'https' ||
        empty($endpointParts['host'])
    ) {
        throw new RuntimeException('Ping4SMS endpoint must be a valid HTTPS URL');
    }

    parse_str((string)($endpointParts['query'] ?? ''), $gatewayParams);
    if (empty($gatewayParams['key'])) {
        throw new RuntimeException('Ping4SMS API key is missing from server configuration');
    }

    // Ping4SMS documents /api/dlrapi with key + messageid parameters.
    $dlrPath = preg_replace('~/smsapi/?$~i', '/dlrapi', (string)($endpointParts['path'] ?? '/api/smsapi'));
    if ($dlrPath === null || $dlrPath === (string)($endpointParts['path'] ?? '')) {
        $dlrPath = rtrim(dirname((string)($endpointParts['path'] ?? '/api/smsapi')), '/') . '/dlrapi';
    }

    $dlrUrl = $endpointParts['scheme'] . '://' . $endpointParts['host'] . $dlrPath . '?' .
        http_build_query([
            'key' => (string)$gatewayParams['key'],
            'messageid' => (string)$otpRow['provider_message_id'],
        ], '', '&', PHP_QUERY_RFC3986);

    $ch = curl_init($dlrUrl);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize Ping4SMS delivery report request');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPGET => true,
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpStatus < 200 || $httpStatus >= 300) {
        error_log(
            'Ping4SMS DLR failed: message_id=' . $otpRow['provider_message_id'] .
            ' http=' . $httpStatus .
            ' curl_errno=' . $curlErrno .
            ' curl_error=' . ($curlError !== '' ? $curlError : 'none')
        );
        respond(['success' => false, 'message' => 'Unable to fetch SMS delivery report right now'], 502);
    }

    $body = trim((string)$response);
    if ($body === '101') {
        respond(['success' => false, 'message' => 'Ping4SMS rejected the API key (error 101)'], 502);
    }
    if ($body === '110') {
        respond(['success' => false, 'message' => 'Ping4SMS did not find this message ID (error 110)'], 502);
    }

    $reports = json_decode($body, true);
    if (!is_array($reports)) {
        error_log(
            'Ping4SMS DLR unexpected response: message_id=' . $otpRow['provider_message_id'] .
            ' body=' . substr(preg_replace('/\\b\\d{10}\\b/', '[MOBILE]', $body) ?? '', 0, 300)
        );
        respond(['success' => false, 'message' => 'Ping4SMS returned an unexpected delivery report'], 502);
    }

    // The documented response is a list of {number, status, time} entries.
    // An empty list means the delivery report is not available yet.
    $matchedReport = null;
    $expectedMobile = preg_replace('/\\D+/', '', (string)$otpRow['mobile']);
    foreach ($reports as $report) {
        if (!is_array($report)) {
            continue;
        }
        $reportedMobile = preg_replace('/\\D+/', '', (string)($report['number'] ?? ''));
        if ($reportedMobile === $expectedMobile) {
            $matchedReport = $report;
            break;
        }
    }

    if ($matchedReport === null) {
        respond([
            'success' => true,
            'message' => 'Delivery report is not available yet',
            'data' => [
                'status' => 'Pending',
                'time' => null,
                'mobile' => '******' . substr($expectedMobile, -4),
            ],
        ]);
    }

    $deliveryStatus = trim((string)($matchedReport['status'] ?? 'Pending'));
    $deliveryTime = trim((string)($matchedReport['time'] ?? ''));

    $save = $pdo->prepare(
        'UPDATE otp_codes
         SET provider_delivery_status = ?, provider_delivery_time = ?
         WHERE id = ?'
    );
    $save->execute([
        $deliveryStatus !== '' ? substr($deliveryStatus, 0, 40) : 'Pending',
        $deliveryTime !== '' ? substr($deliveryTime, 0, 50) : null,
        $otpRow['id'],
    ]);

    respond([
        'success' => true,
        'message' => 'SMS delivery report fetched',
        'data' => [
            'status' => $deliveryStatus !== '' ? $deliveryStatus : 'Pending',
            'time' => $deliveryTime !== '' ? $deliveryTime : null,
            'mobile' => '******' . substr($expectedMobile, -4),
        ],
    ]);
} catch (Throwable $e) {
    error_log('Ping4SMS delivery report: ' . $e->getMessage());
    respond(['success' => false, 'message' => 'Unable to fetch SMS delivery report'], 500);
}
