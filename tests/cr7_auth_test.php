<?php
require_once __DIR__ . '/../cr7_auth.php';
function auth_expect($ok,string $label):void{if(!$ok){fwrite(STDERR,"FAIL: ".$label."\n");exit(1);}}
auth_expect(cr7_auth_normalize_phone('+213 779 145 485')==='+213779145485','international phone');
auth_expect(cr7_auth_normalize_phone('00213 779 145 485')==='+213779145485','00 prefix');
auth_expect(cr7_auth_normalize_phone('0779145485')==='+213779145485','Algerian local phone');
auth_expect(cr7_auth_normalize_phone('213779145485')==='+213779145485','Algerian country code without plus');
auth_expect(cr7_auth_normalize_phone('bad-phone')===null,'invalid phone');
auth_expect(cr7_auth_mask_email('abdaladime@gmail.com')==='ab***@gmail.com','email mask');
auth_expect(cr7_auth_mask_email('x@example.com')==='x***@example.com','short email mask');
auth_expect(cr7_auth_contact_is_own((object)['phone_number'=>'+213779145485','user_id'=>123],123),'own Telegram contact');
auth_expect(!cr7_auth_contact_is_own((object)['phone_number'=>'+213779145485','user_id'=>456],123),'reject another Telegram user contact');
auth_expect(cr7_auth_contact_is_own((object)['phone_number'=>'+213779145485'],123),'accept contact when optional Telegram user_id is omitted');
auth_expect(!cr7_auth_contact_is_own((object)['user_id'=>123],123),'reject contact without phone number');
echo "CR7 auth helper tests passed\n";
