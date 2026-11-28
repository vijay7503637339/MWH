<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/api.php';
require_once __DIR__ . '/../config/security.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['success'=>false,'message'=>'Method not allowed'],405);
$input=jsonInput(); $mobile=preg_replace('/\D+/', '', (string)($input['mobile'] ?? ''));
if (!preg_match('/^[6-9]\d{9}$/',$mobile)) respond(['success'=>false,'message'=>'A valid 10-digit mobile number is required'],422);
try {
 $exists=$pdo->prepare('SELECT id FROM users WHERE mobile=? AND deleted_at IS NULL LIMIT 1'); $exists->execute([$mobile]);
 if($exists->fetch()) respond(['success'=>false,'message'=>'Mobile number is already registered'],409);
 $recent=$pdo->prepare("SELECT COUNT(*) FROM otp_codes WHERE mobile=? AND purpose='signup' AND created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)"); $recent->execute([$mobile]);
 if((int)$recent->fetchColumn()>=5) respond(['success'=>false,'message'=>'OTP limit reached. Please try again later.'],429);
 $otp=(string)random_int(100000,999999); $hash=password_hash($otp,PASSWORD_DEFAULT); $ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
 $pdo->beginTransaction();
 $pdo->prepare("INSERT INTO otp_codes(mobile,purpose,code_hash,expires_at,attempts,max_attempts,requested_ip) VALUES(?,'signup',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),0,5,?)")->execute([$mobile,$hash,$ip]);
 $message='Dear Customer,'.$otp.' is your verification code -PNGOTP';
 $url=str_replace(['Number(s)','Message'],[rawurlencode($mobile),rawurlencode($message)],MWH_PING4SMS_ENDPOINT);
 $ch=curl_init($url);
 curl_setopt_array($ch,[
  CURLOPT_RETURNTRANSFER=>true,
  CURLOPT_CONNECTTIMEOUT=>10,
  CURLOPT_TIMEOUT=>20,
  CURLOPT_SSL_VERIFYPEER=>true,
  CURLOPT_FOLLOWLOCATION=>true,
  CURLOPT_MAXREDIRS=>3,
  CURLOPT_HTTPGET=>true
 ]);
 $response=curl_exec($ch);
 $curlError=curl_error($ch);
 $curlErrno=curl_errno($ch);
 $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
 $contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
 curl_close($ch);

 // Never log the request URL: it contains the private gateway API key.
 // Mask any OTP/mobile values if the provider echoes request details.
 $diagnosticBody=is_string($response)?substr(trim($response),0,600):'';
 $diagnosticBody=preg_replace('/\\b\\d{6}\\b/','[OTP]',$diagnosticBody);
 $diagnosticBody=preg_replace('/\\b\\d{10}\\b/','[MOBILE]',$diagnosticBody);
 $diagnosticBody=preg_replace('/([?&]key=)[^&\\s]+/i','$1[REDACTED]',$diagnosticBody);
 $providerRejected=false;
 $providerReason='';

 if($response===false||$status<200||$status>=300){
  $providerRejected=true;
  $providerReason='transport_or_http_error';
 } elseif(is_string($response)){
  $decoded=json_decode($response,true);
  if(is_array($decoded)){
   $providerStatus=strtolower(trim((string)($decoded['status']??'')));
   $providerError=trim((string)($decoded['error']??''));
   $providerSuccess=$decoded['success']??null;
   if($providerError!=='' ||
      in_array($providerStatus,['error','failed','failure','rejected','unauthorized'],true) ||
      $providerSuccess===false ||
      $providerSuccess===0 ||
      strtolower((string)$providerSuccess)==='false'){
    $providerRejected=true;
    $providerReason='provider_rejected_json';
   }
  } else {
   $plain=strtolower(strip_tags(trim($response)));
   if($plain!=='' && preg_match('/\\b(invalid user|unauthori[sz]ed|invalid api|insufficient balance|low balance|invalid sender|template.*(invalid|mismatch|reject)|rejected|failed|failure|error)\\b/i',$plain)){
    $providerRejected=true;
    $providerReason='provider_rejected_text';
   }
  }
 }

 error_log(
  'Ping4SMS signup OTP: mobile=******'.substr($mobile,-4).
  ' http='.$status.
  ' curl_errno='.$curlErrno.
  ' curl_error='.($curlError!==''?$curlError:'none').
  ' content_type='.($contentType!==''?$contentType:'unknown').
  ' provider_result='.($providerRejected?'rejected':'not_explicitly_rejected').
  ' reason='.($providerReason!==''?$providerReason:'none').
  ' body='.$diagnosticBody
 );

 if($providerRejected){
  $pdo->rollBack();
  respond(['success'=>false,'message'=>'SMS gateway did not accept the OTP request. Please check the server error log or contact SMS provider.'],502);
 }
 $pdo->commit();
 respond(['success'=>true,'message'=>'OTP request accepted by SMS gateway','data'=>['mobile'=>$mobile,'expires_in'=>300]]);
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('Signup OTP send: '.$e->getMessage());respond(['success'=>false,'message'=>'Unable to send OTP'],500);}
