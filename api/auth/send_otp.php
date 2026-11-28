<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/api.php';
require_once __DIR__ . '/../config/security.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Method not allowed'], 405);
}

$input = jsonInput();
$mobile = preg_replace('/\\D+/', '', (string)($input['mobile'] ?? ''));

if (!preg_match('/^[6-9]\\d{9}$/', $mobile)) {
    respond(['success' => false, 'message' => 'A valid 10-digit mobile number is required'], 422);
}

$ping4SmsErrors = [
    '101' => 'Invalid Ping4SMS API user/key',
    '102' => 'Invalid Ping4SMS sender ID',
    '103' => 'Invalid destination mobile number',
    '104' => 'Invalid Ping4SMS route',
    '105' => 'Invalid SMS message',
    '106' => 'Message blocked as spam by provider',
    '107' => 'Message blocked by promotional route policy',
    '108' => 'Insufficient credits on the selected route',
    '109' => 'Promotional route is outside its allowed sending hours',
    '110' => 'Invalid DLT template ID',
];

try {
    $exists = $pdo->prepare(
        'SELECT id FROM users WHERE mobile = ? AND deleted_at IS NULL LIMIT 1'
    );
    $exists->execute([$mobile]);
    if ($exists->fetch()) {
        respond(['success' => false, 'message' => 'Mobile number is already registered'], 409);
    }

    $recent = $pdo->prepare(
        "SELECT COUNT(*) FROM otp_codes
         WHERE mobile = ? AND purpose = 'signup'
           AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)"
    );
    $recent->execute([$mobile]);
    if ((int)$recent->fetchColumn() >= 5) {
        respond(['success' => false, 'message' => 'OTP limit reached. Please try again later.'], 429);
    }

    $endpointParts = parse_url(MWH_PING4SMS_ENDPOINT);
    if (
        !is_array($endpointParts) ||
        strtolower((string)($endpointParts['scheme'] ?? '')) !== 'https' ||
        empty($endpointParts['host']) ||
        empty($endpointParts['path'])
    ) {
        throw new RuntimeException('Ping4SMS endpoint must be a valid HTTPS URL');
    }

    parse_str((string)($endpointParts['query'] ?? ''), $gatewayParams);
    foreach (['key', 'route', 'sender', 'templateid'] as $requiredParam) {
        if (!isset($gatewayParams[$requiredParam]) || trim((string)$gatewayParams[$requiredParam]) === '') {
            throw new RuntimeException('Ping4SMS configuration is missing: ' . $requiredParam);
        }
    }

    $otp = (string)random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $message = 'Dear Customer,' . $otp . ' is your verification code -PNGOTP';

    // The Ping4SMS HTTP API requires URL-encoded SMS content.
    $gatewayParams['number'] = $mobile;
    $gatewayParams['sms'] = $message;
    $url = $endpointParts['scheme'] . '://' . $endpointParts['host'] .
        $endpointParts['path'] . '?' .
        http_build_query($gatewayParams, '', '&', PHP_QUERY_RFC3986);

    $pdo->beginTransaction();

    $insert = $pdo->prepare(
        "INSERT INTO otp_codes
            (mobile, purpose, code_hash, expires_at, attempts, max_attempts, requested_ip)
         VALUES (?, 'signup', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), 0, 5, ?)"
    );
    $insert->execute([$mobile, $otpHash, $ip]);
    $otpRowId = (int)$pdo->lastInsertId();

    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize Ping4SMS request');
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

    // The provider documentation specifies a numeric message ID for accepted
    // messages and numeric error codes 101-110 for rejected requests.
    $providerResponse = is_string($response) ? trim($response) : '';
    $safeProviderResponse = preg_replace('/\\b' . preg_quote($otp, '/') . '\\b/', '[OTP]', $providerResponse);
    $safeProviderResponse = preg_replace('/\\b' . preg_quote($mobile, '/') . '\\b/', '[MOBILE]', (string)$safeProviderResponse);
    $safeProviderResponse = substr((string)$safeProviderResponse, 0, 300);

    error_log(
        'Ping4SMS signup OTP: mobile=******' . substr($mobile, -4) .
        ' http=' . $httpStatus .
        ' curl_errno=' . $curlErrno .
        ' curl_error=' . ($curlError !== '' ? $curlError : 'none') .
        ' response=' . ($safeProviderResponse !== '' ? $safeProviderResponse : '[empty]')
    );

    if ($response === false || $httpStatus < 200 || $httpStatus >= 300) {
        $pdo->rollBack();
        error_log('Ping4SMS transport/HTTP failure for signup OTP.');
        respond(['success' => false, 'message' => 'Ping4SMS connection failed. Please try again.'], 502);
    }

    if (!preg_match('/^\\d+$/', $providerResponse)) {
        $pdo->rollBack();
        respond([
            'success' => false,
            'message' => 'Ping4SMS returned an unexpected response. Please check the server error log.',
        ], 502);
    }

    if (isset($ping4SmsErrors[$providerResponse])) {
        $pdo->rollBack();
        respond([
            'success' => false,
            'message' => 'Ping4SMS error ' . $providerResponse . ': ' . $ping4SmsErrors[$providerResponse],
        ], 502);
    }

    // Any numeric response other than the documented error codes is the
    // provider's unique message ID. Use it for the Delivery Report API.
    $providerMessageId = $providerResponse;
    $deliveryRef = bin2hex(random_bytes(32));
    $deliveryRefHash = hash('sha256', $deliveryRef);

    $saveProviderMessage = $pdo->prepare(
        'UPDATE otp_codes
         SET provider_message_id = ?, delivery_ref_hash = ?
         WHERE id = ?'
    );
    $saveProviderMessage->execute([$providerMessageId, $deliveryRefHash, $otpRowId]);

    $pdo->commit();

    respond([
        'success' => true,
        'message' => 'OTP request accepted by Ping4SMS',
        'data' => [
            'mobile' => $mobile,
            'expires_in' => 300,
            'delivery_ref' => $deliveryRef,
            'provider_message_id' => $providerMessageId,
        ],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Signup OTP send: ' . $e->getMessage());
    respond(['success' => false, 'message' => 'Unable to send OTP. Check the server error log.'], 500);
}
