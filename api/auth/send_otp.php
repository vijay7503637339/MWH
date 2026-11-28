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
 $pdo->prepare("DELETE FROM otp_codes WHERE mobile=? AND purpose='signup'")->execute([$mobile]);
 $pdo->prepare("INSERT INTO otp_codes(mobile,purpose,code_hash,expires_at,attempts,max_attempts,requested_ip) VALUES(?,'signup',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),0,5,?)")->execute([$mobile,$hash,$ip]);
 $pdo->commit();
 $message='Your Maan World Hospitality OTP is '.$otp.'. It is valid for 5 minutes. Do not share it.';
 $url=str_replace(['Number(s)','Message'],[rawurlencode($mobile),rawurlencode($message)],MWH_PING4SMS_ENDPOINT);
 $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true]);
 $response=curl_exec($ch); $error=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
 if($response===false||$status<200||$status>=300){$pdo->prepare("DELETE FROM otp_codes WHERE mobile=? AND purpose='signup'")->execute([$mobile]);error_log('Ping4SMS failed HTTP '.$status.' '.$error);respond(['success'=>false,'message'=>'Unable to send OTP. Please try again.'],502);}
 respond(['success'=>true,'message'=>'OTP sent successfully','data'=>['mobile'=>$mobile,'expires_in'=>300]]);
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('Signup OTP send: '.$e->getMessage());respond(['success'=>false,'message'=>'Unable to send OTP'],500);}
