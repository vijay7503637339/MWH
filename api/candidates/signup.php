<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/api.php';
if($_SERVER['REQUEST_METHOD']!=='POST')respond(['success'=>false,'message'=>'Method not allowed'],405);
$data=jsonInput(); $name=trim((string)($data['name']??'')); $email=strtolower(trim((string)($data['email']??'')));
$mobile=preg_replace('/\D+/', '', (string)($data['mobile']??'')); $password=(string)($data['password']??'');$verificationToken=trim((string)($data['verification_token']??''));
if($name===''||strlen($name)>200)respond(['success'=>false,'message'=>'Name is required (maximum 200 characters)'],422);
if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>190)respond(['success'=>false,'message'=>'A valid email address is required'],422);
if(!preg_match('/^[6-9]\d{9}$/',$mobile))respond(['success'=>false,'message'=>'A valid 10-digit mobile number is required'],422);
if(strlen($password)<8||strlen($password)>72)respond(['success'=>false,'message'=>'Password must be between 8 and 72 characters'],422);
if(strlen($verificationToken)!==64||!ctype_xdigit($verificationToken))respond(['success'=>false,'message'=>'Please verify your mobile number using OTP first'],422);
$parts=preg_split('/\s+/', $name, 2);$first=trim((string)($parts[0]??$name));$last=trim((string)($parts[1]??''));if($last==='')$last=$first;
try{
 $pdo->beginTransaction();
 $otp=$pdo->prepare("SELECT id,code_hash,verified_at,expires_at FROM otp_codes WHERE mobile=? AND purpose='signup' ORDER BY id DESC LIMIT 1 FOR UPDATE");$otp->execute([$mobile]);$otpRow=$otp->fetch(PDO::FETCH_ASSOC);
 if(!$otpRow||$otpRow['verified_at']===null||strtotime((string)$otpRow['expires_at'])<=time()||!password_verify($verificationToken,(string)$otpRow['code_hash']))throw new DomainException('OTP verification has expired or is invalid. Please verify again.');
 $check=$pdo->prepare('SELECT id FROM users WHERE mobile=? OR LOWER(email)=? LIMIT 1');$check->execute([$mobile,$email]);if($check->fetch())throw new DomainException('This mobile number or email is already registered.');
 $insert=$pdo->prepare("INSERT INTO users(mobile,email,password_hash,account_status,verified_at) VALUES(?,?,?,'pending_verification',UTC_TIMESTAMP())");$insert->execute([$mobile,$email,password_hash($password,PASSWORD_DEFAULT)]);
 $userId=(int)$pdo->lastInsertId();$profile=$pdo->prepare('INSERT INTO candidate_profiles(user_id,first_name,last_name,country) VALUES(?,?,?,?)');$profile->execute([$userId,$first,$last,'India']);
 $pdo->prepare('DELETE FROM otp_codes WHERE id=?')->execute([$otpRow['id']]);$pdo->commit();
 respond(['success'=>true,'message'=>'Signup completed successfully. Your account is pending admin verification.','data'=>['user_id'=>$userId,'account_status'=>'pending_verification']],201);
}catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();respond(['success'=>false,'message'=>$e->getMessage()],422);}
catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('Candidate signup: '.$e->getMessage());respond(['success'=>false,'message'=>'Unable to complete signup'],500);}
