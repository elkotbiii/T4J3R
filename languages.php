<?php
/**
 * نظام اللغات المتعددة للبوت Kilwa Talabatuna
 * اللغات المدعومة: العربية (af) والإنجليزية (en) افتراضياً
 * يمكن إضافة المزيد من اللغات بسهولة عن طريق إضافة مصفوفة جديدة
 */

// اللغات المدعومة مع الأعلام والأسماء
$SUPPORTED_LANGUAGES = [
    'ar' => ['name' => 'العربية', 'flag' => '🇸🇦', 'native' => 'العربية', 'rtl' => true],
    'en' => ['name' => 'English', 'flag' => '🇬🇧', 'native' => 'English', 'rtl' => false],
];

// افتراضية: اللغة الافتراضية للبوت
define('DEFAULT_LANGUAGE', 'ar');

// دالة جلب لغة المستخدم من قاعدة البيانات
function getUserLanguage(array $rshq, int $userId): string
{
    $userLang = $rshq['user_languages'][$userId] ?? null;
    if ($userLang !== null && isset($GLOBALS['SUPPORTED_LANGUAGES'][$userLang])) {
        return $userLang;
    }
    return DEFAULT_LANGUAGE;
}

// دالة تعيين لغة المستخدم
function setUserLanguage(array &$rshq, int $userId, string $language): void
{
    if (!isset($rshq['user_languages'])) {
        $rshq['user_languages'] = [];
    }
    $rshq['user_languages'][$userId] = $language;
}

// دالة الترجمة الأساسية - تجلب النص حسب لغة المستخدم
function t(string $key, array $params = [], string $lang = 'ar'): string
{
    global $LANGUAGES;
    if (!isset($GLOBALS['LANGUAGES'])) {
        $GLOBALS['LANGUAGES'] = loadAllLanguages();
    }
    $allLanguages = $GLOBALS['LANGUAGES'];
    $lang = isset($allLanguages[$lang]) ? $lang : DEFAULT_LANGUAGE;

    $text = $allLanguages[$lang][$key] ?? $allLanguages[DEFAULT_LANGUAGE][$key] ?? $key;

    // استبدال المعاملات في النص
    foreach ($params as $search => $replace) {
        $text = str_replace('{' . $search . '}', (string) $replace, $text);
    }

    return $text;
}

// تحميل جميع اللغات من الملف

// ترجمة مركزية للنصوص والأزرار القديمة عند الإرسال، حتى تشمل الوحدات المستقلة.
function localizeBotText(string $text, ?string $language = null): string
{
    $language = $language ?? ($GLOBALS['ACTIVE_USER_LANG'] ?? DEFAULT_LANGUAGE);
    if ($language !== 'en') {
        return $text;
    }

    static $translations = [
        "🔙 القائمة الرئيسية" => "🔙 Main Menu",
        "القائمة الرئيسية" => "Main Menu",
        "🫥 <b>الشحن بـ CCP / BaridiMob</b>" => "🫥 <b>CCP / BaridiMob Top-up</b>",
        "1️⃣ ابعث المبلغ للإدارة" => "1️⃣ Send the amount to support",
        "2️⃣ تستلم بيانات الحساب وتحوّل" => "2️⃣ Receive the account details and transfer the money",
        "3️⃣ تستلم كود الشحن وتكتبه هنا لإضافة الرصيد" => "3️⃣ Receive your recharge code and enter it here to add the balance",
        "💳 <b>المحفظة</b>" => "💳 <b>Wallet</b>",
        "💰 الرصيد:" => "💰 Balance:",
        "حدود الشحن:" => "Top-up limits:",
        "💬 الدفع عبر الإدارة" => "💬 Pay via Support",
        "🌍 <b>اختر الدولة</b>" => "🌍 <b>Choose a Country</b>",
        "عدد الدول:" => "Number of countries:",
        "الصفحة " => "Page ",
        "📲 <b>اختر سيرفر Telegram</b>" => "📲 <b>Choose a Telegram Server</b>",
        "🔎 بحث عن دولة" => "🔎 Search Countries",
        "أوافق على الشروط وأتابع" => "I agree to the terms and continue",
        "إدخال كمية يدويًا" => "Enter quantity manually",
        "متابعة إلى التأكيد" => "Continue to Confirmation",
        "السعر من المزود:" => "Provider price:",
        "المخزون:" => "Stock:",
        "⚠️ <b>WhatsApp يعمل على Android فقط ولا يوجد استرجاع بعد الشراء.</b> لن يتم الشراء دون موافقتك الصريحة." => "⚠️ <b>WhatsApp works on Android only. Purchases are non-refundable.</b> No purchase will be made without your explicit consent.",
        "السعر بالدولار:" => "Price in USD:",
        "🧾 <b>معاينة الطلب</b>" => "🧾 <b>Order Preview</b>",
        "📥 الكمية:" => "📥 Quantity:",
        "💰 السعر:" => "💰 Price:",
        "💵 سعر المزود:" => "💵 Provider price:",
        "💳 رصيد محفظتك:" => "💳 Your wallet balance:",
        "📋 بيانات الطلب:" => "📋 Order details:",
        "✅ رصيد الدولار كافٍ. اضغط «تأكيد الدفع» ليُخصم المبلغ ويُرسل الطلب." => "✅ Your USD balance is sufficient. Tap “Confirm Payment” to deduct the amount and submit the order.",
        "⛔ سعر هذا العرض بالدولار غير مضبوط؛ أوقفنا الشراء لحماية رصيدك." => "⛔ This offer has no valid USD price. Purchasing has been stopped to protect your balance.",
        "⚠️ رصيد الدولار لا يكفي. اشحن محفظتك أولًا ثم أعد المعاينة." => "⚠️ Your USD balance is insufficient. Top up your wallet and preview again.",
        "تأكيد الدفع" => "Confirm Payment",
        "إعادة المعاينة" => "Refresh Preview",
        "🦊 <b>قسم FOX للأرقام</b>" => "🦊 <b>FOX Numbers</b>",
        "📲 أرقام Telegram المؤقتة" => "📲 Temporary Telegram Numbers",
        "📂 حزم جلسات Telegram (.session)" => "📂 Telegram Session Bundles (.session)",
        "📋 طلباتي في FOX" => "📋 My FOX Orders",
        "🔎 مطابقة مرجع الطلب مع FOX" => "🔎 Reconcile Order Reference with FOX",
        "🔐 جلب كود التفعيل" => "🔐 Retrieve Verification Code",
        "📦 تنزيل ZIP" => "📦 Download ZIP",
        "🔄 تحديث الحالة" => "🔄 Refresh Status",
        "🧾 طلب FOX #" => "🧾 FOX Order #",
        "الدولة:" => "Country:",
        "الحالة:" => "Status:",
        "الرقم:" => "Number:",
        "المبلغ:" => "Amount:",
        "انتهت صلاحية القائمة. افتح الدول مجددًا." => "The list has expired. Open the countries list again.",
        "أرسل اسم الدولة أو جزءًا منه للبحث:" => "Send the country name or part of it to search:",
        "أرسل كمية من 1 إلى 20:" => "Send a quantity from 1 to 20:",
        "تم تحديد الكمية:" => "Quantity selected:",
        "متاح" => "Available",
        "غير متاح" => "Unavailable",
        "غير محدد" => "Not specified",
        "لا توجد طلبات بعد." => "There are no orders yet.",
        "🧾 <b>طلباتي</b>" => "🧾 <b>My Orders</b>",
        "رقم الطلب:" => "Order ID:",
        "اسم المنتج" => "Product name",
        "تم إغلاق طلب Binance Pay دون دفع. يمكنك بدء طلب شحن جديد." => "The Binance Pay order was closed without payment. You can start a new deposit request.",
        "رصيد المتجر لدى S7SH غير كافٍ لتنفيذ هذا الطلب حاليًا." => "The S7SH provider balance is insufficient to process this order right now.",
        "لم يُخصم من رصيدك شيء. تواصل مع الإدارة." => "Nothing was deducted from your balance. Contact support.",
        "⚠️ تعذر حساب سعر الطلب لدى S7SH، لم يُخصم أي رصيد." => "⚠️ Could not calculate the S7SH order price. No balance was deducted.",
        "حاول لاحقًا أو تواصل مع الإدارة." => "Try again later or contact support.",
        "تأكيد الشراء" => "Confirm Purchase",
        "إتمام الطلب" => "Complete Order",
        "إلغاء الطلب" => "Cancel Order",
        "السعر غير متاح" => "Price unavailable",
        "الرصيد غير كافٍ" => "Insufficient balance",
        "قيد التحقق" => "Pending verification",
        "قيد التنفيذ" => "Processing",
        "بانتظار المراجعة" => "Pending review",
        "تم التسليم" => "Delivered",
        "تم إلغاء الطلب" => "Order cancelled",
        "تم رفض الطلب" => "Order rejected",
        "تم استرداد المبلغ" => "Amount refunded",
        "الشحن بـ CCP / BaridiMob" => "CCP / BaridiMob top-up",
        "بالدينار · مع الدعم مباشرة" => "In DZD · assisted by support",
        "ابعث المبلغ للإدارة" => "Send the amount to support",
        "تستلم بيانات الحساب وتحوّل" => "Receive the account details and make the transfer",
        "تستلم كود الشحن وتكتبه هنا لإضافة الرصيد" => "Receive your recharge code and enter it here to add the balance",
        "الشحن يتمّ عبر الإدارة فقط." => "Top-ups are handled by support only.",
        "الدفع عبر الإدارة" => "Pay via Support",
        "حدود الشحن:" => "Top-up limits:",
        "اختر طريقة" => "Choose a method",
        "إدارة محفظة الدولار" => "Manage USD Wallet",
        "فعّل أو عطّل وسيلة الدفع." => "Enable or disable a payment method.",
        "بيانات الاستلام للقراءة فقط وتُدار من متغيرات Railway." => "Receiving details are read-only and managed through Railway variables.",
        "طلبات Binance Pay تحتاج إلى مراجعة يدوية" => "Binance Pay orders require manual review",
        "لم يتم تنفيذ أي خصم أو إضافة تلقائية." => "No automatic debit or credit has been made.",
        "لا توجد طلبات شحن معلّقة حاليًا." => "There are no pending deposit requests.",
        "اعتماد وإضافة المبلغ المحوّل" => "Approve and credit transferred amount",
        "رفض الطلب" => "Reject Request",
        "إثبات تحويل طلب الشحن" => "Deposit transfer proof",
        "طلب الدفع غير موجود أو لا يخص حسابك." => "Payment request not found or does not belong to your account.",
        "خدمة Binance Pay غير مهيأة بالكامل حاليًا." => "Binance Pay is not fully configured at the moment.",
        "تم تجهيز طلب الدفع بالدولار عبر Binance Pay." => "Your USD payment request via Binance Pay is ready.",
        "رقم الطلب:" => "Order ID:",
        "بعد إتمام الدفع، اضغط" => "After completing payment, tap",
        "تحقّق من حالة الدفع" => "Check Payment Status",
        "لم تؤكد Binance Pay اكتمال الدفع بعد. الحالة الحالية:" => "Binance Pay has not confirmed the payment yet. Current status:",
        "فتح الدفع الآمن عبر Binance Pay" => "Open secure Binance Pay checkout",
        "إعادة التحقق" => "Check Again",
        "الشراء من مزود الرشق غير مفعّل حاليًا. لم يُخصم أي رصيد." => "Purchasing from the SMM provider is currently disabled. No balance was deducted.",
        "تعذر تأكيد كمية أو سعر الخدمة لدى المزود. لم يُخصم أي رصيد." => "Could not verify the provider service quantity or price. No balance was deducted.",
        "الكمية خارج حدود الخدمة لدى المزود. ابدأ الطلب من جديد." => "Quantity is outside the provider service limits. Please start the order again.",
        "تم تحديث السعر حسب كمية الخدمة. راجع السعر الجديد قبل الدفع." => "The price was updated based on the service quantity. Review the new price before payment.",
        "لا يمكن بيع هذا المنتج قبل توفر سعر موثوق من المزود بالدولار." => "This product cannot be sold until a reliable USD provider price is available.",
        "هذا العرض غير متاح أو لم يُضبط سعره بالدولار بعد." => "This offer is unavailable or its USD price has not been configured yet.",
        "متجر الاشتراكات الرقمية غير مفعّل للشراء حاليًا." => "The digital subscriptions store is not enabled for purchases right now.",
        "لديك طلب سابق لهذا الاشتراك قيد التحقق" => "You already have a pending verification order for this subscription",
        "إجباري" => "Required",
        "اختياري، أرسل - للتخطي" => "Optional, send - to skip",
        "إلغاء الطلب" => "Cancel Order",
        "معاينة وتأكيد الشراء" => "Preview and Confirm Purchase",
        "تم تحديد الكمية:" => "Quantity selected:",
        "أرسل اسم الدولة أو جزءًا منه للبحث:" => "Send the country name or part of it to search:",
        "أرسل كمية من 1 إلى 20:" => "Send a quantity from 1 to 20:",
        "تابع إلى المعاينة." => "Continue to preview.",
        "تم تسجيل موافقتك." => "Your acceptance has been recorded.",
        "قسم FOX للأرقام" => "FOX Numbers",
        "اختر الخدمة:" => "Choose a service:",
        "أرقام Telegram المؤقتة" => "Temporary Telegram Numbers",
        "أرقام WhatsApp" => "WhatsApp Numbers",
        "حزم جلسات Telegram" => "Telegram Session Bundles",
        "أرقام Telegram" => "Telegram Numbers",
        "طلباتي في FOX" => "My FOX Orders",
        "انتهت صلاحية قائمة السيرفرات." => "The server list has expired.",
        "الدولة لم تعد متاحة لدى المزود." => "This country is no longer available from the provider.",
        "نفد مخزون هذه الدولة لدى المزود." => "This country is out of stock at the provider.",
        "لم يعد السعر متاحًا في رد المزود." => "The price is no longer available in the provider response.",
        "📦 حزمة جلسات Telegram جاهزة." => "📦 Your Telegram session bundle is ready.",
        "إثبات تحويل" => "Transfer Proof",
        "المحوّل:" => "Transferred:",
        "المطلوب:" => "Requested:",
        "سعر الصرف المتوقع عند الاعتماد:" => "Expected exchange rate upon approval:",
        "الرصيد التقديري:" => "Estimated balance:",
        "الوسيلة:" => "Method:",
        "المرجع:" => "Reference:",
        "المستخدم:" => "User:",
        "حالة الإيداع:" => "Deposit status:",
        "رقم المعاملة:" => "Transaction ID:",
        "المرسل:" => "Sender:",
        "المستلم:" => "Recipient:",
        "التاريخ:" => "Date:",
        "الحد الأدنى" => "Minimum",
        "الحد الأقصى" => "Maximum",
        "السعر غير متاح" => "Price unavailable",
        "الرصيد غير كافٍ" => "Insufficient balance",
        "رصيدك لا يكفي" => "Your balance is insufficient",
        "تأكيد الطلب" => "Confirm Order",
        "إتمام الطلب" => "Complete Order",
        "تم إنشاء الطلب" => "Order created",
        "تم إلغاء الطلب" => "Order cancelled",
        "تم رفض الطلب" => "Order rejected",
        "تم استرداد المبلغ" => "Amount refunded",
        "تم خصم" => "Deducted",
        "من رصيدك" => "from your balance",
        "أرسل البيانات المطلوبة" => "Send the required information",
        "أرسل رابط" => "Send a link",
        "أرسل رقم" => "Send a number",
        "البلد" => "Country",
        "الدولة" => "Country",
        "السيرفر" => "Server",
        "المنتج" => "Product",
        "الخدمة" => "Service",
        "الباقة" => "Package",
        "العرض" => "Offer",
        "الوصف" => "Description",
        "المتوفر" => "In stock",
        "العدد" => "Count",
        "النتائج" => "Results",
        "بحث" => "Search",
        "تأكيد الشراء" => "Confirm Purchase",
        "هل أنت متأكد" => "Are you sure",
        "تمت العملية بنجاح" => "Operation completed successfully",
        "تعذر إكمال العملية" => "Could not complete the operation",
        "يرجى المحاولة لاحقاً" => "Please try again later",
        "تحتاج إلى مراجعة" => "Requires review",
        "عبر الدعم فقط" => "Support only",
        "غير متاح حالياً" => "Currently unavailable",
        "متاح حالياً" => "Currently available",
        "🟢 متاحة" => "🟢 Available",
        "🔴 غير متاحة" => "🔴 Unavailable",
        "📩 عبر الدعم" => "📩 Via Support",
        "غير مرتبط" => "Not linked",
        "قيد التحقق" => "Pending verification",
        "قيد التنفيذ" => "Processing",
        "بانتظار المراجعة" => "Pending review",
        "تم التسليم" => "Delivered",
        "مكتملة" => "Completed",
        "فشل التنفيذ" => "Execution failed",
        "معلومات الحساب" => "Account Information",
        "اسم المستخدم" => "Username",
        "معرّف المستخدم" => "User ID",
        "أرسل أيدي الشخص الآن لرفعه كآدمن:" => "Send the user ID to promote them to admin:",
        "لا يمكنك رفع أكثر من 7 آدمنية في البوت." => "You cannot add more than 7 admins to the bot.",
        "تم تعيين رسالة الاشتراك بنجاح" => "Subscription message updated successfully",
        "تم تعيين رسالة الترحيب بنجاح" => "Welcome message updated successfully",
        "تحقق من الاشتراك" => "Check Subscription",
        "اشترك في القنوات التالية اولا" => "Please join the following channels first",
        "البوت ليس مشرف بالقناه." => "The bot is not an administrator in the channel.",
        "تم حفظ القناه بنجاح" => "Channel saved successfully",
        "يمكنك الان تعديل العدد المطلوب من اعدادات القناة" => "You can now edit the required member count in channel settings",
        "تم اضافه القناه سابقا." => "This channel has already been added.",
        "تم حذف القناة بنجاح" => "Channel deleted successfully",
        "تم تعديل العدد المطلوب الى" => "Required count updated to",
        "عضو" => "members",
        "قسم الاحصائيات" => "Statistics",
        "قسم الحظر" => "Blocked Users",
        "قسم الادمنيه" => "Admins",
        "الاشتراك الاجباري" => "Mandatory Subscription",
        "الاذاعه" => "Broadcast",
        "النسخ الاحتياطيه" => "Backups",
        "نقل الملكيه" => "Transfer Ownership",
        "اعدادات البوت" => "Bot Settings",
        "عمل البوت" => "Bot Status",
        "حاله التوجيه" => "Forwarding Status",
        "تنبيه الدخول" => "Login Alert",
        "البوت في المجموعات" => "Bot in Groups",
        "منع التكرار" => "Duplicate Prevention",
        "تعديل الازرار" => "Edit Buttons",
        "التصفيه" => "Filtering",
        "مفعل" => "Enabled",
        "معطل" => "Disabled",
        "اضافه قناة" => "Add Channel",
        "تعيين رسالة الاشتراك" => "Set Subscription Message",
        "تعيين رسالة الترحيب" => "Set Welcome Message",
        "معلومات القناة" => "Channel Information",
        "اسم القناة:" => "Channel name:",
        "العدد المطلوب:" => "Required count:",
        "العدد الحالي:" => "Current count:",
        "المتبقي:" => "Remaining:",
        "تبديل الحالة" => "Toggle Status",
        "تعديل العدد المطلوب" => "Edit Required Count",
        "حذف القناة" => "Delete Channel",
        "ارسل العدد الجديد المطلوب من المشتركين (بالأرقام فقط)" => "Send the new required member count (numbers only)",
        "0 يعني لا يوجد حد" => "0 means no limit",
        "تم إغلاق طلب Binance Pay دون دفع. يمكنك بدء طلب شحن جديد." => "The Binance Pay order was closed without payment. You can start a new deposit request.",
        "تعذر قراءة بيانات العميل." => "Could not read customer details.",
        "تعذر حفظ بيانات العميل." => "Could not save customer details.",
        "بيانات العميل غير مكتملة. أعد اختيار وسيلة الدفع." => "Customer details are incomplete. Please select the payment method again.",
        "المبلغ الأقل لشحن الرصيد هو 100 دج." => "The minimum deposit amount is 100 DZD.",
        'تمت العودة من بوابة الدفع' => 'Returned from the payment gateway',
        'لم تكتمل عملية الدفع' => 'The payment was not completed',
        'تم تأكيد الدفع الإلكتروني بنجاح.' => 'Electronic payment was confirmed successfully.',
        'تمت إضافة ' => 'Added ',
        ' إلى محفظتك.' => ' to your wallet.',
        'رصيدك الحالي:' => 'Your current balance:',
        'طريقة الشحن القديمة غير متاحة. استخدم محفظة الدولار.' => 'The old top-up method is unavailable. Please use the USD wallet.',
        'طريقة الشحن القديمة غير متاحة. افتح محفظة الدولار لإرسال طلب شحن جديد.' => 'The old top-up method is unavailable. Open the USD wallet to submit a new deposit request.',
        'بيانات فاتورة النجوم غير مطابقة أو انتهت صلاحيتها. أعد إنشاء طلب الشحن من القائمة.' => 'Telegram Stars invoice details do not match or have expired. Create a new top-up request from the menu.',
        'الخدمات' => 'Services',
        'رجوع للإدارة' => 'Back to Admin',
        'رجوع' => 'Back',
        '⬅️ رجوع' => '⬅️ Back',
        '🔙 Back' => '🔙 Back',
        'إلغاء' => 'Cancel',
        'الغاء' => 'Cancel',
        'تأكيد' => 'Confirm',
        'شراء' => 'Purchase',
        'إضافة' => 'Add',
        'حفظ' => 'Save',
        'حذف' => 'Delete',
        'رفض' => 'Reject',
        'قبول' => 'Approve',
        'تفعيل' => 'Enable',
        'تعطيل' => 'Disable',
        'تحديث' => 'Refresh',
        'مزامنة' => 'Sync',
        'التالي' => 'Next',
        'السابق' => 'Previous',
        'اختر' => 'Choose',
        'اختر وسيلة الدفع' => 'Choose a payment method',
        'اختر القسم' => 'Choose a category',
        'اختر المنتج' => 'Choose a product',
        'اختر الخدمة' => 'Choose a service',
        'طلباتي' => 'My Orders',
        'متابعة الطلب' => 'Track Order',
        'إدارة الحساب' => 'Account Management',
        'المحفظة' => 'Wallet',
        'محفظة الدولار' => 'USD Wallet',
        'سجل المحفظة' => 'Wallet History',
        'شحن بالدولار' => 'Deposit USD',
        'شحن المحفظة بالدولار' => 'Deposit to USD Wallet',
        'كود الشحن' => 'Recharge Code',
        'إنشاء كود شحن' => 'Create Recharge Code',
        'الإحالة' => 'Referral',
        'رابط الإحالة' => 'Referral Link',
        'الأرباح' => 'Earnings',
        'لوحة الإدارة' => 'Admin Panel',
        'الإعدادات' => 'Settings',
        'إعدادات اللغة' => 'Language Settings',
        'تغيير اللغة' => 'Change Language',
        'تم اختيار اللغة' => 'Language selected',
        'القائمة الرئيسية' => 'Main Menu',
        'العودة للقائمة الرئيسية' => 'Back to Main Menu',
        'قناة الإثباتات' => 'Proofs Channel',
        'الشروط والأحكام' => 'Terms and Conditions',
        'الشروط' => 'Terms',
        'المتجر' => 'Store',
        'كل المنتجات' => 'All Products',
        'الألعاب' => 'Games',
        'التطبيقات' => 'Apps',
        'الجوال والاتصالات' => 'Mobile & Telecom',
        'بطاقات الهدايا' => 'Gift Cards',
        'الاشتراكات' => 'Subscriptions',
        'خدمات حصرية' => 'Exclusive Services',
        'أخرى' => 'Other',
        'متوفّر' => 'Available',
        'غير متاحة' => 'Unavailable',
        'غير متاح' => 'Unavailable',
        'عبر الدعم' => 'Via Support',
        'السعر' => 'Price',
        'الكمية' => 'Quantity',
        'المبلغ' => 'Amount',
        'الرصيد' => 'Balance',
        'الحالة' => 'Status',
        'التفاصيل' => 'Details',
        'رقم الطلب' => 'Order ID',
        'لا توجد طلبات حتى الآن.' => 'There are no orders yet.',
        'لا توجد نتائج.' => 'No results found.',
        'لا توجد منتجات متاحة حالياً.' => 'No products are currently available.',
        'أرسل المبلغ الذي تريد شحنه بالدينار الجزائري (دج)، مثال:' => 'Send the amount you want to deposit in Algerian dinars (DZD), for example:',
        'أرسل المبلغ المطلوب بالدولار، مثال:' => 'Send the requested amount in USD, for example:',
        'المبلغ غير صالح.' => 'Invalid amount.',
        'قيمة غير صالحة.' => 'Invalid value.',
        'الطلب غير موجود.' => 'Order not found.',
        'تم إرسال طلبك بنجاح.' => 'Your request has been submitted successfully.',
        'تم حفظ التغييرات بنجاح.' => 'Changes saved successfully.',
        'حدث خطأ، حاول مرة أخرى لاحقاً.' => 'An error occurred. Please try again later.',
        'تعذر تنفيذ العملية.' => 'Could not complete the operation.',
        'تواصل مع الإدارة' => 'Contact support',
        'عذراً، هذه الخدمة غير متاحة حالياً.' => 'Sorry, this service is currently unavailable.',
        'جاري التحميل...' => 'Loading...',
        'يرجى الانتظار...' => 'Please wait...',
        'تم بنجاح' => 'Completed successfully',
        'مكتمل' => 'Completed',
        'قيد المراجعة' => 'Under review',
        'مرفوض' => 'Rejected',
        'ملغي' => 'Cancelled',
        'مسترد' => 'Refunded',
        '🛒 الخدمات' => '🛒 Services',
        '💎 الاشتراكات الرقمية' => '💎 Digital Subscriptions',
        '🛒 قسم ماركت البوت' => '🛒 Bot Marketplace',
        '🦊 أرقام FOX' => '🦊 FOX Numbers',
        '👤 إدارة الحساب' => '👤 Account Management',
        '🎁 الإحالة' => '🎁 Referral',
        '🎟 كود الشحن' => '🎟 Recharge Code',
        '🔎 متابعة الطلب' => '🔎 Track Order',
        '📦 طلباتي' => '📦 My Orders',
        '📢 قناة الإثباتات' => '📢 Proofs Channel',
        '➕ شحن بالدولار' => '➕ Deposit USD',
        '📜 الشروط' => '📜 Terms',
        '💰 محفظة الدولار' => '💰 USD Wallet',
        '🌎 تغيير اللغة' => '🌎 Change Language',
        '⚙️ لوحة الإدارة' => '⚙️ Admin Panel',
    ];

    return strtr($text, $translations);
}

function loadAllLanguages(): array
{
    return [
        'ar' => [
            // ===== لوحة اختيار اللغة =====
            'lang_title' => '🌎 إعدادات اللغة:',
            'lang_back' => '⬅️ رجوع',
            'lang_selected' => '✅ تم اختيار اللغة: {language}',

            // ===== القائمة الرئيسية =====
            'main_title' => '🤖 مرحباً بك في بوت Kilwa Talabatuna\n\nاختر من الخيارات أدناه:',
            'btn_wallet' => '💰 محفظة الدولار',
            'btn_services' => '🛒 الخدمات',
            'btn_orders' => '📦 طلباتي',
            'btn_lang' => '🌎 تغيير اللغة',
            'btn_admin' => '⚙️ لوحة الإدارة',
            'btn_subscriptions' => '💎 الاشتراكات الرقمية',
            'btn_market' => '🛒 قسم ماركت البوت',
            'btn_fox' => '🦊 أرقام FOX',
            'btn_account' => '👤 إدارة الحساب',
            'btn_referral' => '🎁 الإحالة',
            'btn_recharge_code' => '🎟 كود الشحن',
            'btn_track_order' => '🔎 متابعة الطلب',
            'btn_proofs' => '📢 قناة الإثباتات',
            'btn_deposit_usd' => '➕ شحن بالدولار',
            'btn_terms' => '📜 الشروط',
            'btn_order_count' => 'عدد الطلبات: {count}',

            // ===== محفظة الدولار =====
            'wallet_title' => '💵 <b>محفظة الدولار</b>\n━━━━━━━━━━━━━━\n\nرصيدك الحالي: <b>{balance}</b>\n\nيمكنك طلب شحن بالدولار عبر وسائل الدفع المتاحة. تتم إضافة الرصيد بعد مراجعة الإدارة وإثبات التحويل.',
            'btn_deposit' => '➕ شحن المحفظة بالدولار',
            'btn_history' => '📒 سجل المحفظة',
            'btn_home' => '🔙 المحفظة',

            // ===== وسائل الدفع =====
            'choose_payment' => '💳 اختر وسيلة الدفع:',
            'btn_cancel' => '❌ إلغاء',
            'btn_back_wallet' => '🔙 المحفظة',

            // ===== شحن الرصيد =====
            'enter_amount_dzd' => 'أرسل المبلغ الذي تريد شحنه بالدينار الجزائري (دج)، مثال: <code>1000</code>.',
            'enter_amount_usd' => 'أرسل المبلغ المطلوب بالدولار، مثال: <code>10.00</code>.',
            'min_amount_dzd' => 'المبلغ الأقل لشحن الرصيد عبر الدفع الإلكتروني هو 100 دج.',
            'min_amount_usd' => 'الحد الأدنى دولار واحد.',
            'max_amount_usd' => 'المبلغ أكبر من الحد.',
            'amount_invalid_dzd' => 'أرسل مبلغًا صحيحًا بالدينار دون كسور، مثال: 1000.',
            'amount_invalid_usd' => 'أرسل مبلغًا بالدولار صالحًا، مثال: 10.00 (الحد الأقصى 1,000,000 دولار).',

            // ===== الدفع الإلكتروني =====
            'chargily_created' => 'تم إنشاء طلب الدفع الإلكتروني.\nالمبلغ: <b>{amount}</b> (تقريباً {usd} USD)\nطريقة الدفع: <b>{method}</b>\nالمرجع: <code>{ref}</code>\n\nاضغط الزر أدناه لإكمال الدفع الإلكتروني.',
            'chargily_error' => 'تعذر إنشاء رابط الدفع الإلكتروني: {error}. جرب لاحقًا أو تواصل مع الإدارة.',
            'chargily_payment_btn' => '💳 الدفع الإلكتروني',

            // ===== مراجعة البيانات =====
            'review_data' => 'راجع بيانات طلب الشحن:\nالوسيلة: <b>{method}</b>\nالمبلغ: <b>{amount}</b> (تقريباً {usd} USD)\nالمرجع: <code>{ref}</code>\n\nاضغط الإقرار لإرسال الطلب للمراجعة. لن يضاف الرصيد قبل اعتماد الإدارة.',
            'btn_acknowledge' => '☑️ أقر بصحة البيانات وأوافق على المراجعة',

            // ===== نجاح تسجيل الطلب =====
            'deposit_registered' => '✅ تم تسجيل طلب الشحن #{id}.\nالمبلغ المطلوب: {amount}\nالمبلغ المحوّل: {actual}\nسيتم تثبيت سعر الصرف وإضافة الرصيد بعد مراجعة الإدارة.',
            'deposit_review_pending' => '✅ تم التحقق من الدفع بنجاح وتسجيل طلب شحن معلّق للإدارة (#{id}).\nالمبلغ: {amount}\nسيُضاف الرصيد بعد اعتماد الإدارة فقط.',
            'deposit_already_linked' => 'تم تسجيل الدفع سابقًا وربطه بطلب الشحن #{id}. لا يلزم إنشاء طلب آخر؛ الرصيد ينتظر اعتماد الإدارة.',

            // ===== الطلبات =====
            'orders_title' => '📦 <b>طلباتي</b>\n\nلا توجد طلبات حتى الآن.',
            'orders_empty' => 'لا توجد طلبات حتى الآن.',

            // ===== الأخطاء =====
            'error_payment_method' => 'وسيلة الدفع غير متاحة حاليًا.',
            'error_chargily_not_configured' => 'الدفع الإلكتروني غير متاح حاليًا. يرجى التواصل مع الإدارة.',
            'error_local_dzd_not_available' => 'وسائل الدفع المحلية غير متاحة مؤقتًا بسبب عدم ضبط سعر الصرف في إعدادات النظام.',
            'error_binance_not_configured' => 'Binance Pay غير مهيأ: يلزم ضبط BINANCE_PAY_API_KEY وBINANCE_PAY_SECRET_KEY وBINANCE_PAY_WEBHOOK_URL في Railway.',
            'error_binance_disabled' => 'تم إيقاف Binance Pay من الإدارة قبل إنشاء الطلب. اختر وسيلة دفع متاحة.',
            'error_invalid_data' => 'بيانات طلب الإيداع غير صالحة.',
            'error_duplicate' => 'هذا الطلب معتمد سابقًا. لم تتم إضافة أي رصيد جديد.',
            'error_rejected' => '❌ تم رفض طلب الشحن #{id}. تواصل مع الإدارة إذا كنت تعتقد أن هناك خطأ.',
            'error_process_failed' => '⚠️ تعذر تنفيذ الإجراء. ربما تمت مراجعة الطلب مسبقًا.',

            // ===== الإشعارات الإدارية =====
            'admin_notify_new_deposit' => '🔔 طلب شحن جديد #{id}\nالمستخدم: {user}\nالمبلغ: {amount}\nالوسيلة: {method}\nالمرجع: {ref}',

            // ===== لوحة الإدارة (تبقى بالعربية دائمًا) =====
            'admin_title' => '⚙️ <b>Admin Panel</b>\n\nManage the USD wallet and orders.',
            'admin_btn_toggle_methods' => '🔄 إدارة وسائل الدفع',
            'admin_btn_review_deposits' => '📋 Review Deposit Requests',
            'admin_btn_back' => '🔙 Back',

            // ===== شريط المساعدة =====
            'help_text' => 'للحصول على المساعدة، تواصل مع الإدارة عبر البوت.',

            // ===== Telegram Stars =====
            'stars_title' => '⭐ <b>شحن عبر نجوم Telegram</b>\n\n100 نجمة = 1 دولار أمريكي.\nأرسل عدد النجوم التي تريد شراؤها.',
            'stars_enter_amount' => 'أرسل عدد النجوم (مثال: 100 تعني 1 دولار).',
            'stars_invalid' => 'أرسل عدد نجوم صحيحاً (مثال: 100). الحد الأدنى 100 نجمة.',
            'stars_created' => '✅ تم إنشاء طلب الدفع عبر نجوم Telegram.\nعدد النجوم: <b>{stars}</b>\nالمبلغ: <b>{usd} USD</b>\nاضغط زر الدفع أدناه لإكمال الشراء.',
            'stars_payment_btn' => '⭐ الدفع عبر نجوم Telegram',
            'stars_success' => '✅ تم شحن محفظتك بنجاح عبر {stars} نجمة!\nالمبلغ المضاف: <b>{usd} USD</b>\nتمت إضافة الرصيد إلى محفظتك.',
            'stars_error' => '⚠️ حدث خطأ أثناء معالجة الدفع. لم يتم إضافة أي رصيد.',
        ],

        'en' => [
            // ===== لوحة اختيار اللغة =====
            'lang_title' => '🌎 Language Settings:',
            'lang_back' => '⬅️ Back',
            'lang_selected' => '✅ Language selected: {language}',

            // ===== القائمة الرئيسية =====
            'main_title' => '🤖 Welcome to CR7 STORE\n\nChoose an option below:',
            'btn_wallet' => '💰 USD Wallet',
            'btn_services' => '🛒 Services',
            'btn_orders' => '📦 My Orders',
            'btn_lang' => '🌎 Change Language',
            'btn_admin' => '⚙️ Admin Panel',
            'btn_subscriptions' => '💎 Digital Subscriptions',
            'btn_market' => '🛒 Bot Marketplace',
            'btn_fox' => '🦊 FOX Numbers',
            'btn_account' => '👤 Account Management',
            'btn_referral' => '🎁 Referral',
            'btn_recharge_code' => '🎟 Recharge Code',
            'btn_track_order' => '🔎 Track Order',
            'btn_proofs' => '📢 Proofs Channel',
            'btn_deposit_usd' => '➕ Deposit USD',
            'btn_terms' => '📜 Terms',
            'btn_order_count' => 'Total orders: {count}',

            // ===== محفظة الدولار =====
            'wallet_title' => '💵 <b>USD Wallet</b>\n━━━━━━━━━━━━━━\n\nCurrent balance: <b>{balance}</b>\n\nYou can request USD deposit via available payment methods. Balance is added after admin review and proof verification.',
            'btn_deposit' => '➕ Deposit USD',
            'btn_history' => '📒 Wallet History',
            'btn_home' => '🔙 Wallet',

            // ===== وسائل الدفع =====
            'choose_payment' => '💳 Choose a payment method:',
            'btn_cancel' => '❌ Cancel',
            'btn_back_wallet' => '🔙 Wallet',

            // ===== شحن الرصيد =====
            'enter_amount_dzd' => 'Enter the amount you want to deposit in Algerian Dinar (DZD), example: <code>1000</code>.',
            'enter_amount_usd' => 'Enter the amount in USD, example: <code>10.00</code>.',
            'min_amount_dzd' => 'The minimum amount to deposit via online payment is 100 DZD.',
            'min_amount_usd' => 'Minimum is one dollar.',
            'max_amount_usd' => 'Amount exceeds the limit.',
            'amount_invalid_dzd' => 'Enter a valid amount in DZD without decimals, example: 1000.',
            'amount_invalid_usd' => 'Enter a valid USD amount, example: 10.00 (maximum 1,000,000 USD).',

            // ===== الدفع الإلكتروني =====
            'chargily_created' => 'Electronic payment request created.\nAmount: <b>{amount}</b> (approximately {usd} USD)\nPayment method: <b>{method}</b>\nReference: <code>{ref}</code>\n\nPress the button below to complete the electronic payment.',
            'chargily_error' => 'Failed to create electronic payment link: {error}. Try again later or contact support.',
            'chargily_payment_btn' => '💳 Electronic payment',

            // ===== مراجعة البيانات =====
            'review_data' => 'Review your deposit request:\nMethod: <b>{method}</b>\nAmount: <b>{amount}</b> (approximately {usd} USD)\nReference: <code>{ref}</code>\n\nPress confirm to submit the request for review. Balance will not be added before admin approval.',
            'btn_acknowledge' => '☑️ I confirm the data and agree to review',

            // ===== نجاح تسجيل الطلب =====
            'deposit_registered' => '✅ Deposit request #{id} registered.\nRequested amount: {amount}\nConverted amount: {actual}\nExchange rate will be fixed and balance added after admin review.',
            'deposit_review_pending' => '✅ Payment verified and deposit request registered for admin review (#{id}).\nAmount: {amount}\nBalance will be added only after admin approval.',
            'deposit_already_linked' => 'Payment was previously registered and linked to deposit request #{id}. No need to create another request; balance is pending admin approval.',

            // ===== الطلبات =====
            'orders_title' => '📦 <b>My Orders</b>\n\nNo orders yet.',
            'orders_empty' => 'No orders yet.',

            // ===== الأخطاء =====
            'error_payment_method' => 'Payment method is not available at the moment.',
            'error_chargily_not_configured' => 'Electronic payment is currently unavailable. Please contact support.',
            'error_local_dzd_not_available' => 'Local payment methods are temporarily unavailable due to exchange rate not configured.',
            'error_binance_not_configured' => 'Binance Pay is not configured: BINANCE_PAY_API_KEY, BINANCE_PAY_SECRET_KEY and BINANCE_PAY_WEBHOOK_URL must be set in Railway.',
            'error_binance_disabled' => 'Binance Pay was disabled by admin before creating the request. Choose an available payment method.',
            'error_invalid_data' => 'Deposit request data is invalid.',
            'error_duplicate' => 'This request was already approved. No new balance was added.',
            'error_rejected' => '❌ Deposit request #{id} was rejected. Contact support if you believe there is an error.',
            'error_process_failed' => '⚠️ Failed to process the action. The request may have been reviewed already.',

            // ===== الإشعارات الإدارية =====
            'admin_notify_new_deposit' => '🔔 New deposit request #{id}\nUser: {user}\nAmount: {amount}\nMethod: {method}\nReference: {ref}',

            // ===== لوحة الإدارة (تبقى بالعربية دائمًا) =====
            'admin_title' => '⚙️ <b>لوحة الإدارة</b>\n\nإدارة محفظة الدولار والطلبات.',
            'admin_btn_toggle_methods' => '🔄 Manage Payment Methods',
            'admin_btn_review_deposits' => '📋 Review Deposit Requests',
            'admin_btn_back' => '🔙 العودة',

            // ===== شريط المساعدة =====
            'help_text' => 'For support, contact the admin via the bot.',

            // ===== Telegram Stars =====
            'stars_title' => '⭐ <b>Top up via Telegram Stars</b>\n\n100 Stars = 1 USD.\nEnter the number of Stars you want to purchase.',
            'stars_enter_amount' => 'Enter number of Stars (example: 100 = $1).',
            'stars_invalid' => 'Enter a valid Stars count (example: 100). Minimum 100 Stars.',
            'stars_created' => '✅ Telegram Stars payment request created.\nStars: <b>{stars}</b>\nAmount: <b>{usd} USD</b>\nPress the payment button below to complete the purchase.',
            'stars_payment_btn' => '⭐ Pay via Telegram Stars',
            'stars_success' => '✅ Your wallet was topped up with {stars} Stars!\nAmount added: <b>{usd} USD</b>\nThe balance has been added to your wallet.',
            'stars_error' => '⚠️ An error occurred while processing payment. No balance was added.',
        ],
    ];
}
