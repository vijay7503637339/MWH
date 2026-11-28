<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/api.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['success'=>false,'message'=>'Method not allowed'],405);
$input=jsonInput(); $mobile=preg_replace('/\D+/', '', (string)($input['mobile']??'')); $otp=trim((string)($input['otp']??''));
if(!preg_match('/^[6-9]\d{9}$/',$mobile)||!preg_match('/^\d{6}$/',$otp))respond(['success'=>false,'message'=>'Valid mobile number and 6-digit OTP are required'],422);
try{
 $s=$pdo->prepare("SELECT id,code_hash,expires_at,attempts,max_attempts,verified_at FROM otp_codes WHERE mobile=? AND purpose='signup' ORDER BY id DESC LIMIT 1");$s->execute([$mobile]);$row=$s->fetch(PDO::FETCH_ASSOC);
 if(!$row)respond(['success'=>false,'message'=>'OTP not found. Please request a new OTP.'],404);
 if($row['verified_at']!==null)respond(['success'=>false,'message'=>'OTP already used. Please request a new OTP.'],409);
 if(strtotime((string)$row['expires_at'])<=time())respond(['success'=>false,'message'=>'OTP expired. Please request a new OTP.'],410);
 if((int)$row['attempts']>=(int)$row['max_attempts'])respond(['success'=>false,'message'=>'Maximum OTP attempts exceeded. Please request a new OTP.'],429);
 if(!password_verify($otp,(string)$row['code_hash'])){$pdo->prepare('UPDATE otp_codes SET attempts=attempts+1 WHERE id=?')->execute([$row['id']]);respond(['success'=>false,'message'=>'Invalid OTP'],401);}
 $verificationToken=bin2hex(random_bytes(32));
 $pdo->prepare('UPDATE otp_codes SET verified_at=UTC_TIMESTAMP(),code_hash=? WHERE id=? AND verified_at IS NULL')->execute([password_hash($verificationToken,PASSWORD_DEFAULT),$row['id']]);
 respond(['success'=>true,'message'=>'Mobile number verified successfully','data'=>['mobile'=>$mobile,'verification_token'=>$verificationToken]]);
}catch(Throwable $e){error_log('Signup OTP verification: '.$e->getMessage());respond(['success'=>false,'message'=>'OTP verification failed'],500);}
