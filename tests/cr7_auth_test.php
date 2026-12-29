<?php
require_once __DIR__ . '/../cr7_auth.php';
function auth_expect($ok,string $label):void{if(!$ok){fwrite(STDERR,"FAIL: ".$label."\n");exit(1);}}
auth_expect(cr7_auth_normalize_phone('+213 779 145 485')==='+213779145485','international phone');
auth_expect(cr7_auth_normalize_phone('00213 779 145 485')==='+213779145485','00 prefix');
auth_expect(cr7_auth_normalize_phone('0779145485')==='+213779145485','Algerian local phone');
auth_expect(cr7_auth_normalize_phone('bad-phone')===null,'invalid phone');
auth_expect(cr7_auth_mask_email('abdaladime@gmail.com')==='ab***@gmail.com','email mask');
auth_expect(cr7_auth_mask_email('x@example.com')==='x***@example.com','short email mask');
echo "CR7 auth helper tests passed\n";
