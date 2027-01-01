<?php
/**
 * CR7 STORE customer accounts and passwordless email login.
 * SMTP credentials are read only from Railway environment variables.
 */
function cr7_auth_bootstrap(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS cr7_accounts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        telegram_id BIGINT NOT NULL,
        first_name VARCHAR(100) NOT NULL,
        last_name VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(24) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_cr7_accounts_telegram (telegram_id),
        UNIQUE KEY uq_cr7_accounts_email (email),
        UNIQUE KEY uq_cr7_accounts_phone (phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->query("CREATE TABLE IF NOT EXISTS cr7_auth_pending (
        telegram_id BIGINT NOT NULL,
        flow VARCHAR(16) NOT NULL,
        step VARCHAR(32) NOT NULL,
        first_name VARCHAR(100) NOT NULL DEFAULT '',
        last_name VARCHAR(100) NOT NULL DEFAULT '',
        email VARCHAR(254) NOT NULL DEFAULT '',
        phone VARCHAR(24) NOT NULL DEFAULT '',
        expires_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (telegram_id),
        KEY idx_cr7_auth_pending_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->query("CREATE TABLE IF NOT EXISTS cr7_auth_codes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        telegram_id BIGINT NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_cr7_auth_codes_user (telegram_id,id),
        KEY idx_cr7_auth_codes_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function cr7_auth_normalize_phone(string $phone): ?string
{
    $phone=preg_replace('/[^\d+]/','',trim($phone));
    if(strpos($phone,'00')===0)$phone='+'.substr($phone,2);
    if(strpos($phone,'+')!==0) {
        if(preg_match('/^0\d{8,10}$/',$phone)) {
            $phone='+213'.ltrim($phone,'0');
        } elseif(preg_match('/^213\d{9}$/',$phone)) {
            // Some Telegram clients provide the Algerian country code without '+'.
            $phone='+'.$phone;
        }
    }
    return preg_match('/^\+[1-9]\d{7,14}$/',$phone)?$phone:null;
}
function cr7_auth_mask_email(string $email): string
{
    $parts=explode('@',$email,2);if(count($parts)!==2)return '***';
    return mb_substr($parts[0],0,min(2,mb_strlen($parts[0]))).'***@'.$parts[1];
}
function cr7_auth_get_pending(mysqli $db,int $id): ?array
{
    $s=$db->prepare("SELECT * FROM cr7_auth_pending WHERE telegram_id=? AND expires_at>UTC_TIMESTAMP() LIMIT 1");
    if(!$s)return null;$s->bind_param('i',$id);$s->execute();$r=$s->get_result()->fetch_assoc();$s->close();
    return is_array($r)?$r:null;
}
function cr7_auth_pending_set(mysqli $db,int $id,string $flow,string $step,string $first='',string $last='',string $email='',string $phone=''): bool
{
    $s=$db->prepare("INSERT INTO cr7_auth_pending (telegram_id,flow,step,first_name,last_name,email,phone,expires_at)
      VALUES (?,?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE))
      ON DUPLICATE KEY UPDATE flow=VALUES(flow),step=VALUES(step),first_name=VALUES(first_name),last_name=VALUES(last_name),
      email=VALUES(email),phone=VALUES(phone),expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE)");
    if(!$s)return false;$s->bind_param('issssss',$id,$flow,$step,$first,$last,$email,$phone);$ok=$s->execute();$s->close();return $ok;
}
function cr7_auth_clear_pending(mysqli $db,int $id): void
{
    $s=$db->prepare("DELETE FROM cr7_auth_pending WHERE telegram_id=?");if($s){$s->bind_param('i',$id);$s->execute();$s->close();}
}
function cr7_auth_clear_codes(mysqli $db,int $id): void
{
    $s=$db->prepare("DELETE FROM cr7_auth_codes WHERE telegram_id=?");if($s){$s->bind_param('i',$id);$s->execute();$s->close();}
}
function cr7_auth_is_logged_in(mysqli $db,int $id): bool
{
    if($id<=0)return false;$s=$db->prepare("SELECT id FROM cr7_accounts WHERE telegram_id=? LIMIT 1");if(!$s)return false;
    $s->bind_param('i',$id);$s->execute();$ok=(bool)$s->get_result()->fetch_assoc();$s->close();return $ok;
}
function cr7_auth_account_by_phone(mysqli $db,string $phone): ?array
{
    $s=$db->prepare("SELECT id,telegram_id,first_name,last_name,email,phone FROM cr7_accounts WHERE phone=? LIMIT 1");
    if(!$s)return null;$s->bind_param('s',$phone);$s->execute();$r=$s->get_result()->fetch_assoc();$s->close();return is_array($r)?$r:null;
}
function cr7_auth_email_exists(mysqli $db,string $email): bool
{
    $s=$db->prepare("SELECT id FROM cr7_accounts WHERE email=? LIMIT 1");if(!$s)return true;
    $s->bind_param('s',$email);$s->execute();$r=(bool)$s->get_result()->fetch_assoc();$s->close();return $r;
}
function cr7_auth_phone_exists(mysqli $db,string $phone): bool{return cr7_auth_account_by_phone($db,$phone)!==null;}
function cr7_auth_smtp_read($socket): string
{
    $out='';do{$line=fgets($socket,515);if($line===false)throw new RuntimeException('SMTP closed');$out.=$line;}while(isset($line[3])&&$line[3]==='-');return $out;
}
function cr7_auth_smtp_expect($socket,array $codes): string
{
    $r=cr7_auth_smtp_read($socket);if(!preg_match('/^(\d{3})/',$r,$m)||!in_array((int)$m[1],$codes,true))throw new RuntimeException('SMTP command rejected');return $r;
}
function cr7_auth_smtp_command($socket,string $command,array $codes): string
{
    if(fwrite($socket,$command."\r\n")===false)throw new RuntimeException('SMTP write failed');return cr7_auth_smtp_expect($socket,$codes);
}
function cr7_auth_send_email(string $to,string $subject,string $html): bool
{
    $host=trim((string)CR7_SMTP_HOST);$port=(int)CR7_SMTP_PORT;$user=(string)CR7_SMTP_USER;$pass=(string)CR7_SMTP_PASS;
    $from=trim((string)CR7_SMTP_FROM_EMAIL);$fromName=(string)CR7_SMTP_FROM_NAME;$secure=strtolower((string)CR7_SMTP_SECURE);
    if($host===''||$user===''||$pass===''||$from===''||$port<1||$port>65535)return false;
    $transport=($secure==='ssl'||$port===465)?'ssl://':'tcp://';
    $socket=@stream_socket_client($transport.$host.':'.$port,$errno,$errstr,12,STREAM_CLIENT_CONNECT);if(!$socket)return false;
    stream_set_timeout($socket,12);
    try{
        cr7_auth_smtp_expect($socket,[220]);cr7_auth_smtp_command($socket,'EHLO cr7store.local',[250]);
        if($transport==='tcp://'){cr7_auth_smtp_command($socket,'STARTTLS',[220]);if(stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true)throw new RuntimeException('TLS failed');cr7_auth_smtp_command($socket,'EHLO cr7store.local',[250]);}
        cr7_auth_smtp_command($socket,'AUTH LOGIN',[334]);cr7_auth_smtp_command($socket,base64_encode($user),[334]);cr7_auth_smtp_command($socket,base64_encode($pass),[235]);
        cr7_auth_smtp_command($socket,'MAIL FROM:<'.$from.'>',[250]);cr7_auth_smtp_command($socket,'RCPT TO:<'.$to.'>',[250,251]);cr7_auth_smtp_command($socket,'DATA',[354]);
        $message='From: =?UTF-8?B?'.base64_encode($fromName).'?= <'.$from.">\r\n"
          .'To: <'.$to.">\r\n".'Subject: =?UTF-8?B?'.base64_encode($subject)."?=\r\n"
          ."MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\nDate: ".date(DATE_RFC2822)."\r\n\r\n"
          .chunk_split(base64_encode($html))."\r\n.";
        if(fwrite($socket,$message."\r\n")===false)throw new RuntimeException('SMTP DATA failed');
        cr7_auth_smtp_expect($socket,[250]);@fwrite($socket,"QUIT\r\n");fclose($socket);return true;
    }catch(Throwable $e){error_log('[cr7-auth] SMTP delivery failed: '.get_class($e));fclose($socket);return false;}
}
function cr7_auth_issue_code(mysqli $db,int $id): ?string
{
    $s=$db->prepare("SELECT created_at FROM cr7_auth_codes WHERE telegram_id=? ORDER BY id DESC LIMIT 1");
    if($s){$s->bind_param('i',$id);$s->execute();$last=$s->get_result()->fetch_assoc();$s->close();if($last&&(time()-strtotime((string)$last['created_at']))<60)return null;}
    $code=(string)random_int(100000,999999);cr7_auth_clear_codes($db,$id);$hash=password_hash($code,PASSWORD_DEFAULT);
    $s=$db->prepare("INSERT INTO cr7_auth_codes (telegram_id,code_hash,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))");
    if(!$s)return null;$s->bind_param('is',$id,$hash);$ok=$s->execute();$s->close();return $ok?$code:null;
}
function cr7_auth_send_code(mysqli $db,int $chat,int $id,string $email): bool
{
    $code=cr7_auth_issue_code($db,$id);if($code===null){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_rate_limit')]);return false;}
    $en=($GLOBALS['ACTIVE_USER_LANG']??'ar')==='en';$subject=$en?'CR7 Store login verification code':'رمز التحقق لتسجيل الدخول - CR7 Store';
    $body=$en?'<h2>CR7 Store</h2><p>Your login verification code:</p><p style="font-size:30px;font-weight:bold;letter-spacing:6px">'.$code.'</p><p>Expires in 10 minutes. Ignore this email if you did not request it.</p>':
      '<div style="direction:rtl;text-align:right"><h2>CR7 Store</h2><p>رمز التحقق لتسجيل الدخول:</p><p style="font-size:30px;font-weight:bold;letter-spacing:6px">'.$code.'</p><p>تنتهي صلاحية الرمز خلال 10 دقائق.</p></div>';
    if(!cr7_auth_send_email($email,$subject,$body)){cr7_auth_clear_codes($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_unavailable')]);return false;}
    bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_code_sent',['email'=>cr7_auth_mask_email($email)]),'reply_markup'=>json_encode(['inline_keyboard'=>[
      [['text'=>__('auth_resend'),'callback_data'=>'cr7auth|resend']],[['text'=>__('auth_cancel'),'callback_data'=>'cr7auth|cancel']]
    ]])]);return true;
}
/**
 * Telegram's Contact.user_id is optional in the Bot API. When supplied,
 * it must match the sender; when omitted, keep the contact usable on clients
 * that omit this optional field, while still requiring a non-empty phone.
 */
function cr7_auth_contact_is_own($contact, int $senderId): bool
{
    if (!is_object($contact) || trim((string) ($contact->phone_number ?? '')) === '') return false;
    if (property_exists($contact, 'user_id') && $contact->user_id !== null && (int) $contact->user_id > 0) {
        return (int) $contact->user_id === $senderId;
    }
    return true;
}

function cr7_auth_phone_keyboard(): string
{
    return json_encode(['keyboard'=>[[['text'=>__('auth_share_phone'),'request_contact'=>true]],[['text'=>__('auth_cancel')]]],'resize_keyboard'=>true,'one_time_keyboard'=>true],JSON_UNESCAPED_UNICODE);
}
function cr7_auth_send_welcome(int $chat): void
{
    bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_welcome_title'),'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>[
      [['text'=>__('auth_register'),'callback_data'=>'cr7auth|register','style'=>'success'],['text'=>__('auth_login'),'callback_data'=>'cr7auth|login','style'=>'primary']],
      [['text'=>__('auth_help'),'callback_data'=>'cr7auth|help','style'=>'secondary']]
    ]],JSON_UNESCAPED_UNICODE)]);
}
function cr7_auth_send_main_menu(int $chat, ?int $userId = null): void
{
    $userId = $userId ?? (int) ($GLOBALS['from_id'] ?? $chat);
    $channel = ltrim((string) ($GLOBALS['chnl'] ?? ''), '@');
    $count = (int) ($GLOBALS['bot_tlb'] ?? 0);
    $keyboard = function_exists('cr7_localized_main_keyboard')
        ? cr7_localized_main_keyboard($channel, $count)
        : [[['text' => __('btn_market'), 'callback_data' => 'user_market']]];
    $keyboard[] = [['text' => ($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '🎁 Free Gift Activation' : '🎁 التفعيل المجاني بالدعوات', 'callback_data' => 'cr7fg|list']];
    $keyboard[] = [['text' => ($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '🏆 Levels & Points' : '🏆 نظام المستويات والنقاط', 'callback_data' => 'cr7level|home']];

    // Reuse the store's established, localized welcome template after auth.
    // The parser also fetches the live USD wallet balance from the active DB.
    $db = $GLOBALS['db'] ?? null;
    $accountName = '';
    if ($db instanceof mysqli) {
        $stmt = $db->prepare('SELECT first_name FROM cr7_accounts WHERE telegram_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            if ($stmt->execute()) {
                $account = $stmt->get_result()->fetch_assoc();
                $accountName = trim((string) ($account['first_name'] ?? ''));
            }
            $stmt->close();
        }
    }

    $name = trim((string) ($GLOBALS['name'] ?? ''));
    if ($name === '') $name = $accountName;
    if ($name === '') $name = __('main_title');
    $username = trim((string) ($GLOBALS['user'] ?? ''));
    $state = $GLOBALS['rshq'] ?? [];
    $share = (int) ($state['mshark'][$userId] ?? 0);
    $orders = (int) ($state['tlby'][$userId] ?? 0);
    $template = (string) ($state['start_message'] ?? "🛒 <b>أهلاً بك في CR7 STORE</b>\n\n<blockquote>بوابتك إلى المنتجات الرقمية — تسليم فوري على مدار الساعة</blockquote>\n\n<blockquote>👤 <b>معلومات الحساب</b>\n🔤 المعرّف: <code>{user_id}</code>\n👤 الاسم: {first_name}\n📩 اليوزر: {username}\n💰 الرصيد: <b>{balance}</b></blockquote>\n\nاختر من القائمة بالأسفل ⬇️");
    $message = function_exists('parse_start_message')
        ? parse_start_message($template, 0, 'USD', $share, $orders, $userId, $name, $username)
        : __('main_title');

    bot('sendMessage', [
        'chat_id' => $chat,
        'text' => $message,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE),
    ]);
}
function cr7_auth_send_help(int $chat): void
{
    bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_help_text'),'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>__('auth_back'),'callback_data'=>'cr7auth|back']]]])]);
}
function cr7_auth_handle_callback(mysqli $db,int $chat,int $id,string $callback): void
{
    $action=explode('|',$callback)[1]??'';bot('answerCallbackQuery',['callback_query_id'=>$GLOBALS['update']->callback_query->id??'']);
    if($action==='help'){cr7_auth_send_help($chat);return;}
    if($action==='back'||$action==='cancel'){cr7_auth_clear_pending($db,$id);cr7_auth_clear_codes($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_cancelled'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_welcome($chat);return;}
    if($action==='register'){cr7_auth_clear_codes($db,$id);cr7_auth_pending_set($db,$id,'register','register_first_name');bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_first_name')]);return;}
    if($action==='login'){cr7_auth_clear_codes($db,$id);cr7_auth_pending_set($db,$id,'login','login_phone');bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_login_phone'),'reply_markup'=>cr7_auth_phone_keyboard()]);return;}
    if($action==='resend'){$p=cr7_auth_get_pending($db,$id);if(!$p||$p['step']!=='login_code'){cr7_auth_send_welcome($chat);return;}cr7_auth_send_code($db,$chat,$id,(string)$p['email']);}
}
function cr7_auth_finish_login(mysqli $db,int $chat,int $id,array $account): void
{
    $accountId=(int)$account['id'];$s=$db->prepare("SELECT id FROM cr7_accounts WHERE telegram_id=? AND id<>? LIMIT 1");
    if(!$s){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_unavailable')]);return;}
    $s->bind_param('ii',$id,$accountId);$s->execute();$conflict=(bool)$s->get_result()->fetch_assoc();$s->close();
    if($conflict){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_account_conflict')]);return;}
    $s=$db->prepare("UPDATE cr7_accounts SET telegram_id=? WHERE id=?");if(!$s){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_unavailable')]);return;}
    $s->bind_param('ii',$id,$accountId);$ok=$s->execute();$s->close();
    if(!$ok){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_account_conflict')]);return;}
    cr7_auth_clear_pending($db,$id);cr7_auth_clear_codes($db,$id);
    bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_login_success'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_main_menu($chat, $id);
}
function cr7_auth_handle_message(mysqli $db,$message,int $chat,int $id,array $pending): void
{
    $text=trim((string)($message->text??''));$step=(string)($pending['step']??'');
    if($text===__('auth_cancel')){cr7_auth_clear_pending($db,$id);cr7_auth_clear_codes($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_cancelled'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_welcome($chat);return;}
    if($step==='register_first_name'){
      if(mb_strlen($text)<2||mb_strlen($text)>100){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_first_name')]);return;}
      cr7_auth_pending_set($db,$id,'register','register_last_name',$text);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_last_name')]);return;
    }
    if($step==='register_last_name'){
      if(mb_strlen($text)<2||mb_strlen($text)>100){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_last_name')]);return;}
      cr7_auth_pending_set($db,$id,'register','register_email',(string)$pending['first_name'],$text);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_email')]);return;
    }
    if($step==='register_email'){
      $email=strtolower($text);if(!filter_var($email,FILTER_VALIDATE_EMAIL)||mb_strlen($email)>254){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_invalid')]);return;}
      if(cr7_auth_email_exists($db,$email)){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_used')]);return;}
      cr7_auth_pending_set($db,$id,'register','register_phone',(string)$pending['first_name'],(string)$pending['last_name'],$email);
      bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_ask_phone'),'reply_markup'=>cr7_auth_phone_keyboard()]);return;
    }
    if($step==='register_phone'||$step==='login_phone'){
      $contact=$message->contact??null;
      $contactUserId = is_object($contact) && isset($contact->user_id) ? (int)$contact->user_id : null;
      $contactPhonePresent = is_object($contact) && trim((string)($contact->phone_number??'')) !== '';
      $contactOwn = cr7_auth_contact_is_own($contact,$id);
      if (!$contactOwn) {
        // Diagnostic metadata only: never log the customer's phone number or email.
        error_log('CR7 auth contact rejected: '.json_encode([
          'step'=>$step,
          'sender_id'=>$id,
          'message_has_contact'=>is_object($contact),
          'contact_type'=>gettype($contact),
          'contact_user_id'=>$contactUserId,
          'contact_phone_present'=>$contactPhonePresent,
          'message_keys'=>is_object($message)?array_keys(get_object_vars($message)):[],
        ],JSON_UNESCAPED_SLASHES));
        bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_phone_share_required'),'reply_markup'=>cr7_auth_phone_keyboard()]);return;
      }
      $phone=cr7_auth_normalize_phone((string)($contact->phone_number??''));
      if($phone===null){
        // Log only shape/validation metadata; never log the phone number itself.
        error_log('CR7 auth contact rejected: '.json_encode([
          'step'=>$step,
          'sender_id'=>$id,
          'message_has_contact'=>is_object($contact),
          'contact_user_id'=>$contactUserId,
          'contact_phone_present'=>$contactPhonePresent,
          'phone_format_valid'=>false,
        ],JSON_UNESCAPED_SLASHES));
        bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_phone_share_required'),'reply_markup'=>cr7_auth_phone_keyboard()]);return;
      }
      if($step==='register_phone'){
        if(cr7_auth_phone_exists($db,$phone)){cr7_auth_clear_pending($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_phone_used'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_welcome($chat);return;}
        $first=(string)$pending['first_name'];$last=(string)$pending['last_name'];$email=(string)$pending['email'];
        $s=$db->prepare("INSERT INTO cr7_accounts (telegram_id,first_name,last_name,email,phone) VALUES (?,?,?,?,?)");
        if(!$s){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_unavailable')]);return;}
        $s->bind_param('issss',$id,$first,$last,$email,$phone);$ok=$s->execute();$errno=$s->errno;$s->close();
        if(!$ok){bot('sendMessage',['chat_id'=>$chat,'text'=>$errno===1062?__('auth_email_used'):__('auth_email_unavailable')]);return;}
        cr7_auth_clear_pending($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_registered'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_main_menu($chat, $id);return;
      }
      $account=cr7_auth_account_by_phone($db,$phone);
      if(!$account){cr7_auth_clear_pending($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_not_registered'),'reply_markup'=>json_encode(['remove_keyboard'=>true])]);cr7_auth_send_welcome($chat);return;}
      cr7_auth_pending_set($db,$id,'login','login_code','','',(string)$account['email'],$phone);cr7_auth_send_code($db,$chat,$id,(string)$account['email']);return;
    }
    if($step==='login_code'){
      if(!preg_match('/^\d{6}$/',$text)){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_code_invalid')]);return;}
      $s=$db->prepare("SELECT id,code_hash,attempts,expires_at FROM cr7_auth_codes WHERE telegram_id=? ORDER BY id DESC LIMIT 1");
      if(!$s){bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_email_unavailable')]);return;}
      $s->bind_param('i',$id);$s->execute();$row=$s->get_result()->fetch_assoc();$s->close();
      if(!$row||strtotime((string)$row['expires_at'])<=time()){cr7_auth_clear_codes($db,$id);cr7_auth_pending_set($db,$id,'login','login_phone');bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_code_expired'),'reply_markup'=>cr7_auth_phone_keyboard()]);return;}
      if(!password_verify($text,(string)$row['code_hash'])){
        $attempts=(int)$row['attempts']+1;
        if($attempts>=5){cr7_auth_clear_codes($db,$id);cr7_auth_clear_pending($db,$id);bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_code_attempts')]);cr7_auth_send_welcome($chat);return;}
        $u=$db->prepare("UPDATE cr7_auth_codes SET attempts=? WHERE id=?");if($u){$codeId=(int)$row['id'];$u->bind_param('ii',$attempts,$codeId);$u->execute();$u->close();}
        bot('sendMessage',['chat_id'=>$chat,'text'=>__('auth_code_invalid')]);return;
      }
      $account=cr7_auth_account_by_phone($db,(string)$pending['phone']);if(!$account){cr7_auth_clear_pending($db,$id);cr7_auth_clear_codes($db,$id);cr7_auth_send_welcome($chat);return;}
      cr7_auth_finish_login($db,$chat,$id,$account);
    }
}
