<?php
$update = json_decode(file_get_contents("php://input"));
$message = $update->message ?? null;
$chat_id = $message->chat->id ?? $update->callback_query->message->chat->id;
$message_id = $message->message_id ?? $update->callback_query->message->message_id;
$data = $update->callback_query->data ?? null;
$text = $message->text ?? null;
$from_id = $message->from->id ?? $update->callback_query->from->id;
$username = $message->from->username ?? $update->callback_query->from->username;
$bot_id = bot('getMe')->result->id;
$joo_path = "kilwa/$bot_id/joo.json";
if(!file_exists("kilwa/$bot_id")) mkdir("kilwa/$bot_id", 0777, true);
$joo = file_exists($joo_path) ? json_decode(file_get_contents($joo_path), true) : [];
function save($array){
global $joo_path;
file_put_contents($joo_path, json_encode($array, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
$joo['main_buttons_status'] = $joo['main_buttons_status'] ?? "✅";
if ($data == "zrar") {
$rows = $joo['rows'] ?? [];
foreach($rows as $ri => $row){
$has_buttons = false;
foreach($row as $btn_id){
if(isset($joo['joos'][$btn_id]) || isset($joo['links'][$btn_id])){
$has_buttons = true;
break;
}
}
if(!$has_buttons){
unset($rows[$ri]);
}
}
$rows = array_values($rows);
$joo['rows'] = $rows;
save($joo);
$reply_markup = [];
foreach ($rows as $i => $row) {
$currentRow = [];
foreach ($row as $btn_id) {
if (isset($joo['joos'][$btn_id])) {
$color = $joo['joos'][$btn_id]['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $joo['joos'][$btn_id]['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $joo['joos'][$btn_id]['name'], 'callback_data' => 'zh|' . $btn_id, 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $joo['joos'][$btn_id]['name'], 'callback_data' => 'zh|' . $btn_id, 'style' => $color];
}
} elseif (isset($joo['links'][$btn_id])) {
$color = $joo['links'][$btn_id]['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $joo['links'][$btn_id]['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $joo['links'][$btn_id]['name'], 'url' => $joo['links'][$btn_id]['url'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $joo['links'][$btn_id]['name'], 'url' => $joo['links'][$btn_id]['url'], 'style' => $color];
}
}
}
if(!empty($currentRow)){
$currentRow[] = ['text' => '➕', 'callback_data' => 'addbtn|' . $i];
$reply_markup[] = $currentRow;
}
}
$reply_markup[] = [['text' => '➕ اضافة صف جديد', 'callback_data' => 'addbtn']];
$reply_markup[] = [['text' => "الازرار الاساسية : {$joo['main_buttons_status']}", 'callback_data' => "toggle_main_buttons"]];
$reply_markup[] = [['text' => 'رجوع', 'callback_data' => 'setting']];
$reply_markup = json_encode(['inline_keyboard' => $reply_markup]);
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• مرحبا بك في قسم الازرار\n- يمكنك اضافة ازرار جديدة او حذفها",
'parse_mode' => 'markdown',
'reply_markup' => $reply_markup,
]);
$joo['n'] = null;
$joo['mode'] = null;
save($joo);
exit;
}
if ($data == "toggle_main_buttons") {
$joo['main_buttons_status'] = ($joo['main_buttons_status'] == "✅") ? "❌" : "✅";
save($joo);
$rows = $joo['rows'] ?? [];
$reply_markup = [];
foreach ($rows as $i => $row) {
$currentRow = [];
foreach ($row as $btn_id) {
if (isset($joo['joos'][$btn_id])) {
$color = $joo['joos'][$btn_id]['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $joo['joos'][$btn_id]['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $joo['joos'][$btn_id]['name'], 'callback_data' => 'zh|' . $btn_id, 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $joo['joos'][$btn_id]['name'], 'callback_data' => 'zh|' . $btn_id, 'style' => $color];
}
} elseif (isset($joo['links'][$btn_id])) {
$color = $joo['links'][$btn_id]['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $joo['links'][$btn_id]['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $joo['links'][$btn_id]['name'], 'url' => $joo['links'][$btn_id]['url'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $joo['links'][$btn_id]['name'], 'url' => $joo['links'][$btn_id]['url'], 'style' => $color];
}
}
}
$currentRow[] = ['text' => '➕', 'callback_data' => 'addbtn|' . $i];
$reply_markup[] = $currentRow;
}
$reply_markup[] = [['text' => '➕ اضافة صف جديد', 'callback_data' => 'addbtn']];
$reply_markup[] = [['text' => "الازرار الاساسية : {$joo['main_buttons_status']}", 'callback_data' => "toggle_main_buttons"]];
$reply_markup[] = [['text' => 'رجوع', 'callback_data' => 'setting']];
$reply_markup = json_encode(['inline_keyboard' => $reply_markup]);
bot('editMessageReplyMarkup', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'reply_markup' => $reply_markup,
]);
exit;
}
if($text == "مشاهدة الازرار" or $text == 'مشاهده الازرار'){
$tm = "";
foreach ($update->message->reply_to_message->reply_markup->inline_keyboard as $row) {
foreach ($row as $button) {
if (isset($button->text)) {
$r = $button->text;
$dat = $button->callback_data ?? $button->url;
if($button->callback_data){
$dat = "joo:". base64_encode($dat);
}
$tm = $tm ."\n • $r -> `$dat`";
}
}
}
bot("sendmessage",[
'chat_id' => $chat_id,
'text' => $tm."\n\n• الكودات الخاصة بالازرار",
'parse_mode' => 'markdown',
'reply_to_message_id' => $message_id,
]);
exit();
}
if (preg_match("/^addbtn(\\|(.+))?$/", $data, $m)) {
$joo['mode'] = 'add';
$joo['row_index'] = isset($m[2]) ? (int)$m[2] : count($joo['rows'] ?? []);
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• ارسل اسم الزر المراد اضافته\n- يمكنك استخدام ايموجي مميز مع النص",
'parse_mode' => 'markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'رجوع', 'callback_data' => 'zrar']]
]
])
]);
save($joo);
exit;
}
if ($text != '/start' && $text != null && $joo['mode'] == 'add') {
$emoji_id = null;
$clean_text = $text;
if(isset($update->message->entities)){
foreach($update->message->entities as $ent){
if($ent->type == "custom_emoji"){
$emoji_id = $ent->custom_emoji_id;
$offset = $ent->offset;
$length = $ent->length;
$clean_text = mb_substr($text, 0, $offset) . mb_substr($text, $offset + $length);
}
}
}
$clean_text = preg_replace('/[\x{1F300}-\x{1FAFF}]/u', '', $clean_text);
$clean_text = trim($clean_text);
$joo['n'] = $clean_text;
if($emoji_id){
$joo['n_emoji'] = $emoji_id;
} else {
$joo['n_emoji'] = null;
}
$joo['mode'] = 'addm';
save($joo);
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "• ارسل الان المحتوى المراد اضافته الى الزر\n\n- يمكنك ارسال نص (يدعم الماركداون)\n- يمكنك ارسال رابط يبدأ بـ http\n- يمكنك ارسال كود كول باك",
'parse_mode' => 'MarkDown',
]);
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "• يمكنك استخدام الهاشتاجات التالية:\n1. #name : اسم الشخص\n2. #username : معرف المستخدم\n3. #id : ايدي الشخص\n4. #coin : رصيد محفظة الدولار\n5. #coin_used : إجمالي المصروف بالدولار\n6. #orders_count : عدد طلباتك\n7. #bot_orders : عدد طلبات البوت\n8. #invites : عدد دعواتك\n9. #invite_link : رابط الدعوة الخاص بك\n10. #top_invites : ترتيب المدعوين\n11. #funding_count : عدد التمويلات النشطة\n12. #funding_channels : قنوات تحت التمويل\n13. #currency : USD",
//'parse_mode' => 'MarkDown',
]);
exit;
}
if ($text != '/start' && $joo['mode'] == 'addm') {
$code = uniqid();
$row = $joo['row_index'] ?? 0;
$name = $joo['n'];
$emoji_id = $joo['n_emoji'] ?? null;
if (preg_match("#^https?://#", $text)) {
$joo['links'][$code] = [
'name' => $name,
'emoji' => $emoji_id,
'url' => $text,
'color' => 'default'
];
$joo['rows'][$row][] = $code;
$replyText = "• تم حفظ الزر (رابط)";
} elseif (preg_match("#^joo:#", $text)) {
$callback = base64_decode(str_replace("joo:", "", $text));
$joo['joos'][$code] = [
'name' => $name,
'emoji' => $emoji_id,
'mo' => $callback,
'Type' => 'callback',
'color' => 'default'
];
$joo['rows'][$row][] = $code;
$replyText = "• تم حفظ الزر (كول باك)";
} else {
$joo['joos'][$code] = [
'name' => $name,
'emoji' => $emoji_id,
'mo' => $text,
'Type' => 'EditMessageText',
'color' => 'default'
];
$joo['rows'][$row][] = $code;
$replyText = "• تم حفظ الزر (نص)";
}
$joo['n'] = null;
$joo['n_emoji'] = null;
$joo['mode'] = null;
unset($joo['row_index']);
save($joo);
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => $replyText,
'parse_mode' => 'MarkDown',
'reply_markup' => json_encode([
'inline_keyboard' => [[['text' => 'رجوع', 'callback_data' => 'zrar']]]
])
]);
exit;
}
$zhend = explode("|", $data);
if ($zhend[0] == "zh") {
$id = $zhend[1];
if (isset($joo['joos'][$id])) {
$btn = $joo['joos'][$id];
$name = $btn['name'];
$mo = $btn['mo'];
$type = $btn['Type'];
$current_color = $btn['color'] ?? "default";
$emoji = $btn['emoji'] ?? null;
$color_display = "عادي";
if($current_color == "danger"){$color_display = "احمر";}
if($current_color == "primary"){$color_display = "ازرق";}
if($current_color == "success"){$color_display = "اخضر";}
if($current_color == "default"){$color_display = "عادي";}
$buttons = [];
if ($type == "callback") {
$fro = "كود كول باك";
$buttons[] = [['text' => "🎨 تغيير اللون (الحالي: $color_display)", 'callback_data' => "color_menu|$id"]];
$buttons[] = [['text' => "🗑 مسح الزر", 'callback_data' => "delete|$id"]];
$buttons[] = [['text' => "🔙 رجوع", 'callback_data' => "zrar"]];
} else {
$fro = "محتوى نصي";
$show = [
"EditMessageText" => "تعديل الرسالة",
"sendMessage" => "ارسال الرسالة",
"sendMessageSilent" => "همسة"
][$type] ?? "تعديل الرسالة";
$buttons[] = [['text' => "🎨 تغيير اللون (الحالي: $color_display)", 'callback_data' => "color_menu|$id"]];
$buttons[] = [['text' => "📝 طريقة العرض: $show", 'callback_data' => "showtype:$id"]];
$buttons[] = [['text' => "✏️ تعديل المحتوى", 'callback_data' => "editcontent|$id"]];
$buttons[] = [['text' => "🗑 مسح الزر", 'callback_data' => "delete|$id"]];
$buttons[] = [['text' => "🔙 رجوع", 'callback_data' => "zrar"]];
}
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اسم الزر:™[$name] \n\n• نوع الزر: $fro\n\n`$mo`",
'parse_mode' => "markdown",
'disable_web_page_preview' => true,
'reply_markup' => json_encode(['inline_keyboard' => $buttons])
]);
exit;
}
if (isset($joo['links'][$id])) {
$name = $joo['links'][$id]['name'];
$url = $joo['links'][$id]['url'];
$current_color = $joo['links'][$id]['color'] ?? "default";
$color_display = "عادي";
if($current_color == "danger"){$color_display = "احمر";}
if($current_color == "primary"){$color_display = "ازرق";}
if($current_color == "success"){$color_display = "اخضر";}
if($current_color == "default"){$color_display = "عادي";}
$buttons = [
[['text' => "🎨 تغيير اللون (الحالي: $color_display)", 'callback_data' => "color_menu_link|$id"]],
[['text' => "🔗 تعديل الرابط", 'callback_data' => "editlink|$id"]],
[['text' => "🗑 مسح الزر", 'callback_data' => "delete|$id"]],
[['text' => "🔙 رجوع", 'callback_data' => "zrar"]]
];
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اسم الزر: [$name] \n\n• نوع الزر: رابط خارجي\n\n`$url`",
'parse_mode' => "markdown",
'disable_web_page_preview' => true,
'reply_markup' => json_encode(['inline_keyboard' => $buttons])
]);
exit;
}
}
if(preg_match("/^color_menu\|(.+)$/", $data, $m)){
$id = $m[1];
$color_options = [
['text' => "🔴 احمر", 'callback_data' => "changecolor|$id|danger"],
['text' => "🔵 ازرق", 'callback_data' => "changecolor|$id|primary"],
['text' => "🟢 اخضر", 'callback_data' => "changecolor|$id|success"],
['text' => "⚪ عادي (بدون لون)", 'callback_data' => "changecolor|$id|default"]
];
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اختر اللون الجديد للزر",
'parse_mode' => "markdown",
'reply_markup' => json_encode(['inline_keyboard' => [$color_options, [['text' => "🔙 رجوع", 'callback_data' => "zh|$id"]]]])
]);
exit;
}
if(preg_match("/^color_menu_link\|(.+)$/", $data, $m)){
$id = $m[1];
$color_options = [
['text' => "🔴 احمر", 'callback_data' => "changelinkcolor|$id|danger"],
['text' => "🔵 ازرق", 'callback_data' => "changelinkcolor|$id|primary"],
['text' => "🟢 اخضر", 'callback_data' => "changelinkcolor|$id|success"],
['text' => "⚪ عادي (بدون لون)", 'callback_data' => "changelinkcolor|$id|default"]
];
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اختر اللون الجديد للزر",
'parse_mode' => "markdown",
'reply_markup' => json_encode(['inline_keyboard' => [$color_options, [['text' => "🔙 رجوع", 'callback_data' => "zh|$id"]]]])
]);
exit;
}
if(preg_match("/^changecolor\|(.+)\|(.+)$/", $data, $m)){
$id = $m[1];
$new_color = $m[2];
if(isset($joo['joos'][$id])){
$joo['joos'][$id]['color'] = $new_color;
save($joo);
$color_name = "عادي";
if($new_color == "danger"){$color_name = "احمر";}
if($new_color == "primary"){$color_name = "ازرق";}
if($new_color == "success"){$color_name = "اخضر";}
bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id,'text'=>"تم تغيير اللون الى $color_name",'show_alert'=>false]);
bot('editMessageText',[
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• تم تغيير لون الزر الى $color_name بنجاح",
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zh|$id"]]]])
]);
}
exit;
}
if(preg_match("/^changelinkcolor\|(.+)\|(.+)$/", $data, $m)){
$id = $m[1];
$new_color = $m[2];
if(isset($joo['links'][$id])){
$joo['links'][$id]['color'] = $new_color;
save($joo);
$color_name = "عادي";
if($new_color == "danger"){$color_name = "احمر";}
if($new_color == "primary"){$color_name = "ازرق";}
if($new_color == "success"){$color_name = "اخضر";}
bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id,'text'=>"تم تغيير اللون الى $color_name",'show_alert'=>false]);
bot('editMessageText',[
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• تم تغيير لون الزر الى $color_name بنجاح",
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zh|$id"]]]])
]);
}
exit;
}
if(preg_match("/^editcontent\|(.+)$/", $data, $m)){
$id = $m[1];
if(isset($joo['joos'][$id])){
$joo['mode'] = "editcontent";
$joo['edit_id'] = $id;
save($joo);
bot('editMessageText',[
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• ارسل المحتوى الجديد للزر\n\nيمكنك استخدام الهاشتاجات:\n#name, #username, #id, #coin",
'parse_mode' => 'markdown',
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zh|$id"]]]])
]);
}
exit;
}
if($joo['mode'] == "editcontent" && $text != null && $text != "/start"){
$id = $joo['edit_id'];
if(isset($joo['joos'][$id])){
$joo['joos'][$id]['mo'] = $text;
$joo['mode'] = null;
unset($joo['edit_id']);
save($joo);
bot('sendMessage',[
'chat_id' => $chat_id,
'text' => "• تم تحديث المحتوى بنجاح",
'parse_mode' => 'markdown',
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zh|$id"]]]])
]);
}
exit;
}
if (preg_match("#^showtype:(.+)$#", $data, $m)) {
$id = $m[1];
if (!isset($joo['joos'][$id])) exit;
$curr = $joo['joos'][$id]['Type'];
$options = [
['EditMessageText', 'تعديل الرسالة'],
['sendMessage', 'ارسال الرسالة'],
['sendMessageSilent', 'همسة']
];
$markup = [];
foreach ($options as [$code, $label]) {
$check = ($code == $curr) ? "✅ " : "";
$markup[] = [['text' => $check . $label, 'callback_data' => "settype:$code:$id"]];
}
$markup[] = [['text' => "رجوع", 'callback_data' => "zh|$id"]];
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اختر طريقة عرض النص للزر:\n\n{$joo['joos'][$id]['name']}",
'parse_mode' => "markdown",
'reply_markup' => json_encode(['inline_keyboard' => $markup])
]);
exit;
}
if (preg_match("#^settype:(EditMessageText|sendMessage|sendMessageSilent):(.+)$#", $data, $m)) {
$new = $m[1];
$id = $m[2];
if (!isset($joo['joos'][$id])) exit;
$joo['joos'][$id]['Type'] = $new;
save($joo);
$show = [
"EditMessageText" => "تعديل الرسالة",
"sendMessage" => "ارسال الرسالة",
"sendMessageSilent" => "همسة"
][$new];
bot('answerCallbackQuery', [
'callback_query_id' => $update->callback_query->id,
'text' => "تم التغيير الى: $show",
'show_alert' => false
]);
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• تم تغيير طريقة عرض الزر:\n{$joo['joos'][$id]['name']}",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zh|$id"]]]
])
]);
exit;
}
$edit = explode("|", $data);
if ($edit[0] == "editlink") {
$id = $edit[1];
if (isset($joo['links'][$id])) {
$joo['mode'] = "editlink";
$joo['edit_id'] = $id;
save($joo);
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• ارسل الرابط الجديد لهذا الزر",
'parse_mode' => 'markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zrar"]]]
])
]);
exit;
}
}
if ($joo['mode'] == "editlink" && $text != null && $text != "/start") {
$id = $joo['edit_id'];
if (preg_match("#^https?://#", $text)) {
$joo['links'][$id]['url'] = $text;
$joo['mode'] = null;
unset($joo['edit_id']);
save($joo);
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "• تم تحديث الرابط بنجاح",
'parse_mode' => 'markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zrar"]]]
])
]);
} else {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "• الرابط غير صالح\nارسل رابط يبدأ بـ http او https",
'parse_mode' => 'markdown'
]);
}
exit;
}
$zdelete = explode("|", $data);
if ($zdelete[0] == "delete") {
$id = $zdelete[1];
$btn_name = "هذا الزر";
if (isset($joo['joos'][$id])) {
$btn_name = $joo['joos'][$id]['name'];
unset($joo['joos'][$id]);
} elseif (isset($joo['links'][$id])) {
$btn_name = $joo['links'][$id]['name'];
unset($joo['links'][$id]);
}
foreach($joo['rows'] as $ri => $row){
foreach($row as $bi => $bid){
if($bid == $id){
unset($joo['rows'][$ri][$bi]);
$joo['rows'][$ri] = array_values($joo['rows'][$ri]);
}
}
}
save($joo);
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "• اسم الزر: $btn_name\n\n- تم مسح الزر بنجاح",
'parse_mode' => "markdown",
'disable_web_page_preview' => true,
'reply_markup' => json_encode([
'inline_keyboard' => [[['text' => "رجوع", 'callback_data' => "zrar"]]]
])
]);
exit;
}
