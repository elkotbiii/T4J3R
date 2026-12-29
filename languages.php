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
        '🔙 العودة' => '🔙 Back',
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
            'admin_title' => '⚙️ <b>لوحة الإدارة</b>\n\nإدارة محفظة الدولار والطلبات.',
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
            'main_title' => '🤖 Welcome to Kilwa Talabatuna Bot\n\nChoose from the options below:',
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
            'admin_btn_review_deposits' => '📋 مراجعة طلبات الشحن',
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
