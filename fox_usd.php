<?php
/**
 * FOX SMS integration for the USD-wallet Kilwa Talabatuna store.
 * Supported: Telegram numbers, WhatsApp numbers, Telegram .session bundles.
 * SMM endpoints are intentionally excluded.
 */
if (!defined('FOX_BASE_URL')) define('FOX_BASE_URL', 'https://api.foxsms.store/api');
if (!defined('FOX_API_KEY')) define('FOX_API_KEY', '');
if (!defined('FOX_LIVE_ORDERS')) define('FOX_LIVE_ORDERS', '0');
function fox_order_id_is_after_attempt_watermark(int $orderId, int $watermark): bool {
    return $orderId > $watermark;
}

function fox_db(mysqli $db, string $sql, string $types = '', array $params = []) {
    $stmt=$db->prepare($sql); if(!$stmt) return false;
    if($types!=='') $stmt->bind_param($types,...$params);
    if(!$stmt->execute()){ $stmt->close(); return false; }
    $res=$stmt->get_result();
    if($res===false){$stmt->close();return true;}
    $rows=[]; while($row=$res->fetch_assoc()) $rows[]=$row; $stmt->close(); return $rows;
}
function fox_bootstrap(mysqli $db): void {
    $db->query("CREATE TABLE IF NOT EXISTS fox_user_state (user_id BIGINT PRIMARY KEY,state VARCHAR(40) NOT NULL DEFAULT '',payload LONGTEXT NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS fox_orders (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT NOT NULL,kind VARCHAR(20) NOT NULL,
      server_name VARCHAR(40) NOT NULL DEFAULT '',country_name VARCHAR(120) NOT NULL DEFAULT '',country_code VARCHAR(40) NOT NULL DEFAULT '',
      client_ref VARCHAR(64) NOT NULL,provider_order_id VARCHAR(100) NOT NULL DEFAULT '',phone_number VARCHAR(80) NOT NULL DEFAULT '',
      price_usd_cents INT NOT NULL DEFAULT 0,amount_points INT NOT NULL DEFAULT 0,wallet_ledger_key VARCHAR(120) NOT NULL DEFAULT '',quantity INT NOT NULL DEFAULT 1,
      status VARCHAR(32) NOT NULL DEFAULT 'submitting',provider_payload LONGTEXT NULL,last_code_check DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_fox_client_ref(client_ref),KEY k_fox_user(user_id),KEY k_fox_provider_order(provider_order_id),KEY k_fox_status(status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $column = $db->query("SHOW COLUMNS FROM fox_orders LIKE 'wallet_ledger_key'");
    if ($column && $column->num_rows === 0) $db->query("ALTER TABLE fox_orders ADD COLUMN wallet_ledger_key VARCHAR(120) NOT NULL DEFAULT '' AFTER amount_points");
}
function fox_state_get(mysqli $db,int $uid): array {
    $r=fox_db($db,"SELECT state,payload FROM fox_user_state WHERE user_id=? LIMIT 1",'i',[$uid]);
    if(!is_array($r)||empty($r[0])) return ['state'=>'','payload'=>[]];
    $p=json_decode((string)$r[0]['payload'],true); return ['state'=>(string)$r[0]['state'],'payload'=>is_array($p)?$p:[]];
}
function fox_state_set(mysqli $db,int $uid,string $state,array $payload=[]): void {
    $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    fox_db($db,"INSERT INTO fox_user_state(user_id,state,payload) VALUES(?,?,?) ON DUPLICATE KEY UPDATE state=VALUES(state),payload=VALUES(payload)",'iss',[$uid,$state,$json?:'{}']);
    $db->commit(); $db->begin_transaction();
}
function fox_api(string $method,string $path,?array $body=null): array {
    if(trim((string)FOX_API_KEY)==='') return ['ok'=>false,'status'=>0,'error'=>'FOX_API_KEY غير مضبوط في Railway.'];
    $url=rtrim(FOX_BASE_URL,'/').'/'.ltrim($path,'/');
    $headers=['X-API-Key: '.trim((string)FOX_API_KEY),'Accept: application/json']; $raw='';
    if($body!==null){$raw=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$headers[]='Content-Type: application/json';}
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>strtoupper($method),CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    if($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$raw);
    $response=curl_exec($ch);$error=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($response===false) return ['ok'=>false,'status'=>$status,'error'=>'تعذر الاتصال بمزود FOX: '.$error,'ambiguous'=>true];
    $json=json_decode((string)$response,true);
    if($status>=200&&$status<300&&is_array($json)) return ['ok'=>true,'status'=>$status,'data'=>$json];
    $message=is_array($json)?(string)($json['message']??$json['error']??$json['detail']??'استجابة غير متوقعة من FOX'):'استجابة غير صالحة من FOX';
    return ['ok'=>false,'status'=>$status,'error'=>$message,'data'=>is_array($json)?$json:null,'ambiguous'=>($status===0||($status>=300&&$status<400)||$status>=500||($status>=200&&$status<300)||in_array($status,[408,409,429],true))];
}
function fox_list($v): array {
    if(!is_array($v)) return [];
    if(array_is_list($v)) return $v;
    foreach(['data','countries','servers','orders','items','results','list'] as $k) if(isset($v[$k])&&is_array($v[$k])) {$x=fox_list($v[$k]);if($x)return $x;}
    return [];
}
function fox_val(array $a,array $keys,$default=null) {
    foreach($keys as $k) if(array_key_exists($k,$a)&&$a[$k]!==null&&$a[$k]!=='') return $a[$k];
    return $default;
}
function fox_name($v): string {
    if(!is_array($v)) return (string)$v;
    return (string)fox_val($v,['country_name_ar','name_ar','arabic_name','ar_name','country_name','country','name','title','label'],'دولة غير معروفة');
}
function fox_country_iso2(array $v): string {
    $raw = fox_val($v, ['iso2','iso','country_iso','country_code','country','code','name','title','label','id'], '');
    $code = strtoupper(trim((string) $raw));
    return preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
}
function fox_country_display_name(array $v): string {
    $language = $GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar');
    if ($language === 'en') {
        foreach (['country_name_en', 'name_en', 'english_name', 'en_name', 'name', 'country_name'] as $key) {
            if (isset($v[$key]) && is_string($v[$key])) {
                $candidate = trim($v[$key]);
                if ($candidate !== '' && !preg_match('/^[a-z]{2}$/i', $candidate)
                    && preg_match('/^[\\x00-\\x7F]+$/', $candidate)) {
                    return $candidate;
                }
            }
        }
        $iso = fox_country_iso2($v);
        if ($iso !== '' && class_exists('Locale')) {
            $localized = Locale::getDisplayRegion('-' . $iso, 'en');
            if (is_string($localized) && $localized !== '' && $localized !== $iso) return $localized;
        }
        static $en = [
            'AE'=>'United Arab Emirates','AF'=>'Afghanistan','AR'=>'Argentina','AU'=>'Australia',
            'BD'=>'Bangladesh','BE'=>'Belgium','BR'=>'Brazil','CA'=>'Canada','CH'=>'Switzerland',
            'CL'=>'Chile','CN'=>'China','CO'=>'Colombia','DE'=>'Germany','DK'=>'Denmark',
            'DZ'=>'Algeria','EG'=>'Egypt','ES'=>'Spain','FR'=>'France','GB'=>'United Kingdom',
            'GH'=>'Ghana','GR'=>'Greece','HK'=>'Hong Kong','ID'=>'Indonesia','IN'=>'India',
            'IQ'=>'Iraq','IR'=>'Iran','IT'=>'Italy','JO'=>'Jordan','JP'=>'Japan','KE'=>'Kenya',
            'KR'=>'South Korea','KW'=>'Kuwait','LB'=>'Lebanon','LY'=>'Libya','MA'=>'Morocco',
            'MX'=>'Mexico','MY'=>'Malaysia','NG'=>'Nigeria','NL'=>'Netherlands','NO'=>'Norway',
            'NZ'=>'New Zealand','OM'=>'Oman','PK'=>'Pakistan','PH'=>'Philippines','PL'=>'Poland',
            'PT'=>'Portugal','QA'=>'Qatar','RU'=>'Russia','SA'=>'Saudi Arabia','SE'=>'Sweden',
            'SG'=>'Singapore','TH'=>'Thailand','TN'=>'Tunisia','TR'=>'Türkiye','TW'=>'Taiwan',
            'UA'=>'Ukraine','US'=>'United States','VN'=>'Vietnam','YE'=>'Yemen','ZA'=>'South Africa'
        ];
        if ($iso !== '' && isset($en[$iso])) return $en[$iso];
        $rawName = trim(fox_name($v));
        if ($rawName !== '' && preg_match('/^[\\x00-\\x7F]+$/', $rawName)
            && !preg_match('/^[a-z]{2}$/i', $rawName)) return $rawName;
        return $iso !== '' ? 'Country (' . $iso . ')' : 'Unknown country';
    }

    static $ar = [
        'AD'=>'أندورا',
        'AE'=>'الإمارات العربية المتحدة',
        'AF'=>'أفغانستان',
        'AG'=>'أنتيغوا وبربودا',
        'AI'=>'أنغويلا',
        'AL'=>'ألبانيا',
        'AM'=>'أرمينيا',
        'AO'=>'أنغولا',
        'AQ'=>'أنتاركتيكا',
        'AR'=>'الأرجنتين',
        'AS'=>'ساموا الأمريكية',
        'AT'=>'النمسا',
        'AU'=>'أستراليا',
        'AW'=>'أروبا',
        'AX'=>'جزر آلاند',
        'AZ'=>'أذربيجان',
        'BA'=>'البوسنة والهرسك',
        'BB'=>'بربادوس',
        'BD'=>'بنغلاديش',
        'BE'=>'بلجيكا',
        'BF'=>'بوركينا فاسو',
        'BG'=>'بلغاريا',
        'BH'=>'البحرين',
        'BI'=>'بوروندي',
        'BJ'=>'بنين',
        'BL'=>'سان بارتليمي',
        'BM'=>'برمودا',
        'BN'=>'بروناي',
        'BO'=>'بوليفيا',
        'BQ'=>'هولندا الكاريبية',
        'BR'=>'البرازيل',
        'BS'=>'جزر البهاما',
        'BT'=>'بوتان',
        'BV'=>'جزيرة بوفيه',
        'BW'=>'بوتسوانا',
        'BY'=>'بيلاروس',
        'BZ'=>'بليز',
        'CA'=>'كندا',
        'CC'=>'جزر كوكوس (كيلينغ)',
        'CD'=>'الكونغو - كينشاسا',
        'CF'=>'جمهورية أفريقيا الوسطى',
        'CG'=>'الكونغو - برازافيل',
        'CH'=>'سويسرا',
        'CI'=>'ساحل العاج',
        'CK'=>'جزر كوك',
        'CL'=>'تشيلي',
        'CM'=>'الكاميرون',
        'CN'=>'الصين',
        'CO'=>'كولومبيا',
        'CR'=>'كوستاريكا',
        'CU'=>'كوبا',
        'CV'=>'الرأس الأخضر',
        'CW'=>'كوراساو',
        'CX'=>'جزيرة كريسماس',
        'CY'=>'قبرص',
        'CZ'=>'التشيك',
        'DE'=>'ألمانيا',
        'DJ'=>'جيبوتي',
        'DK'=>'الدانمرك',
        'DM'=>'دومينيكا',
        'DO'=>'جمهورية الدومينيكان',
        'DZ'=>'الجزائر',
        'EC'=>'الإكوادور',
        'EE'=>'إستونيا',
        'EG'=>'مصر',
        'EH'=>'الصحراء الغربية',
        'ER'=>'إريتريا',
        'ES'=>'إسبانيا',
        'ET'=>'إثيوبيا',
        'FI'=>'فنلندا',
        'FJ'=>'فيجي',
        'FK'=>'جزر فوكلاند',
        'FM'=>'ميكرونيزيا',
        'FO'=>'جزر فارو',
        'FR'=>'فرنسا',
        'GA'=>'الغابون',
        'GB'=>'المملكة المتحدة',
        'GD'=>'غرينادا',
        'GE'=>'جورجيا',
        'GF'=>'غويانا الفرنسية',
        'GG'=>'غيرنزي',
        'GH'=>'غانا',
        'GI'=>'جبل طارق',
        'GL'=>'غرينلاند',
        'GM'=>'غامبيا',
        'GN'=>'غينيا',
        'GP'=>'غوادلوب',
        'GQ'=>'غينيا الاستوائية',
        'GR'=>'اليونان',
        'GS'=>'جورجيا الجنوبية وجزر ساندويتش الجنوبية',
        'GT'=>'غواتيمالا',
        'GU'=>'غوام',
        'GW'=>'غينيا بيساو',
        'GY'=>'غيانا',
        'HK'=>'هونغ كونغ الصينية (منطقة إدارية خاصة)',
        'HM'=>'جزيرة هيرد وجزر ماكدونالد',
        'HN'=>'هندوراس',
        'HR'=>'كرواتيا',
        'HT'=>'هايتي',
        'HU'=>'هنغاريا',
        'ID'=>'إندونيسيا',
        'IE'=>'أيرلندا',
        'IL'=>'إسرائيل',
        'IM'=>'جزيرة مان',
        'IN'=>'الهند',
        'IO'=>'الإقليم البريطاني في المحيط الهندي',
        'IQ'=>'العراق',
        'IR'=>'إيران',
        'IS'=>'آيسلندا',
        'IT'=>'إيطاليا',
        'JE'=>'جيرسي',
        'JM'=>'جامايكا',
        'JO'=>'الأردن',
        'JP'=>'اليابان',
        'KE'=>'كينيا',
        'KG'=>'قيرغيزستان',
        'KH'=>'كمبوديا',
        'KI'=>'كيريباتي',
        'KM'=>'جزر القمر',
        'KN'=>'سانت كيتس ونيفيس',
        'KP'=>'كوريا الشمالية',
        'KR'=>'كوريا الجنوبية',
        'KW'=>'الكويت',
        'KY'=>'جزر كايمان',
        'KZ'=>'كازاخستان',
        'LA'=>'لاوس',
        'LB'=>'لبنان',
        'LC'=>'سانت لوسيا',
        'LI'=>'ليختنشتاين',
        'LK'=>'سريلانكا',
        'LR'=>'ليبيريا',
        'LS'=>'ليسوتو',
        'LT'=>'ليتوانيا',
        'LU'=>'لوكسمبورغ',
        'LV'=>'لاتفيا',
        'LY'=>'ليبيا',
        'MA'=>'المغرب',
        'MC'=>'موناكو',
        'MD'=>'مولدوفا',
        'ME'=>'الجبل الأسود',
        'MF'=>'سان مارتن',
        'MG'=>'مدغشقر',
        'MH'=>'جزر مارشال',
        'MK'=>'مقدونيا الشمالية',
        'ML'=>'مالي',
        'MM'=>'ميانمار (بورما)',
        'MN'=>'منغوليا',
        'MO'=>'منطقة ماكاو الإدارية الخاصة',
        'MP'=>'جزر ماريانا الشمالية',
        'MQ'=>'جزر المارتينيك',
        'MR'=>'موريتانيا',
        'MS'=>'مونتسرات',
        'MT'=>'مالطا',
        'MU'=>'موريشيوس',
        'MV'=>'جزر المالديف',
        'MW'=>'ملاوي',
        'MX'=>'المكسيك',
        'MY'=>'ماليزيا',
        'MZ'=>'موزمبيق',
        'NA'=>'ناميبيا',
        'NC'=>'كاليدونيا الجديدة',
        'NE'=>'النيجر',
        'NF'=>'جزيرة نورفولك',
        'NG'=>'نيجيريا',
        'NI'=>'نيكاراغوا',
        'NL'=>'هولندا',
        'NO'=>'النرويج',
        'NP'=>'نيبال',
        'NR'=>'ناورو',
        'NU'=>'نيوي',
        'NZ'=>'نيوزيلندا',
        'OM'=>'عُمان',
        'PA'=>'بنما',
        'PE'=>'بيرو',
        'PF'=>'بولينيزيا الفرنسية',
        'PG'=>'بابوا غينيا الجديدة',
        'PH'=>'الفلبين',
        'PK'=>'باكستان',
        'PL'=>'بولندا',
        'PM'=>'سان بيير ومكويلون',
        'PN'=>'جزر بيتكيرن',
        'PR'=>'بورتوريكو',
        'PS'=>'الأراضي الفلسطينية',
        'PT'=>'البرتغال',
        'PW'=>'بالاو',
        'PY'=>'باراغواي',
        'QA'=>'قطر',
        'RE'=>'روينيون',
        'RO'=>'رومانيا',
        'RS'=>'صربيا',
        'RU'=>'روسيا',
        'RW'=>'رواندا',
        'SA'=>'المملكة العربية السعودية',
        'SB'=>'جزر سليمان',
        'SC'=>'سيشل',
        'SD'=>'السودان',
        'SE'=>'السويد',
        'SG'=>'سنغافورة',
        'SH'=>'سانت هيلينا',
        'SI'=>'سلوفينيا',
        'SJ'=>'سفالبارد وجان ماين',
        'SK'=>'سلوفاكيا',
        'SL'=>'سيراليون',
        'SM'=>'سان مارينو',
        'SN'=>'السنغال',
        'SO'=>'الصومال',
        'SR'=>'سورينام',
        'SS'=>'جنوب السودان',
        'ST'=>'ساو تومي وبرينسيبي',
        'SV'=>'السلفادور',
        'SX'=>'سانت مارتن',
        'SY'=>'سوريا',
        'SZ'=>'إسواتيني',
        'TC'=>'جزر توركس وكايكوس',
        'TD'=>'تشاد',
        'TF'=>'الأقاليم الجنوبية الفرنسية',
        'TG'=>'توغو',
        'TH'=>'تايلاند',
        'TJ'=>'طاجيكستان',
        'TK'=>'توكيلاو',
        'TL'=>'تيمور - ليشتي',
        'TM'=>'تركمانستان',
        'TN'=>'تونس',
        'TO'=>'تونغا',
        'TR'=>'تركيا',
        'TT'=>'ترينيداد وتوباغو',
        'TV'=>'توفالو',
        'TW'=>'تايوان',
        'TZ'=>'تنزانيا',
        'UA'=>'أوكرانيا',
        'UG'=>'أوغندا',
        'UM'=>'جزر الولايات المتحدة النائية',
        'US'=>'الولايات المتحدة',
        'UY'=>'أورغواي',
        'UZ'=>'أوزبكستان',
        'VA'=>'الفاتيكان',
        'VC'=>'سانت فنسنت وجزر غرينادين',
        'VE'=>'فنزويلا',
        'VG'=>'جزر فيرجن البريطانية',
        'VI'=>'جزر فيرجن الأمريكية',
        'VN'=>'فيتنام',
        'VU'=>'فانواتو',
        'WF'=>'جزر والس وفوتونا',
        'WS'=>'ساموا',
        'YE'=>'اليمن',
        'YT'=>'مايوت',
        'ZA'=>'جنوب أفريقيا',
        'ZM'=>'زامبيا',
        'ZW'=>'زيمبابوي'
    ];
    foreach (['country_name_ar','name_ar','arabic_name','ar_name'] as $key) {
        if (isset($v[$key]) && is_string($v[$key]) && trim($v[$key]) !== '') {
            $candidate = trim($v[$key]);
            if (!preg_match('/^[a-z]{2}$/i', $candidate)) return $candidate;
        }
    }
    $iso = fox_country_iso2($v);
    if ($iso !== '' && isset($ar[$iso])) return $ar[$iso];
    $name = trim(fox_name($v));
    if (preg_match('/^[a-z]{2}$/i', $name)) {
        $code = strtoupper($name);
        return $ar[$code] ?? 'دولة غير معروفة';
    }
    static $byName = [
        'Algeria'=>'الجزائر','Egypt'=>'مصر','Morocco'=>'المغرب','Tunisia'=>'تونس',
        'Saudi Arabia'=>'السعودية','United Arab Emirates'=>'الإمارات','UAE'=>'الإمارات',
        'United States'=>'الولايات المتحدة','United Kingdom'=>'المملكة المتحدة',
        'South Korea'=>'كوريا الجنوبية','Russia'=>'روسيا','Türkiye'=>'تركيا','Turkey'=>'تركيا'
    ];
    return $byName[$name] ?? ($name !== '' ? $name : 'دولة غير معروفة');
}
/** Premium flag emoji IDs for common FOX number-purchase countries. */
function fox_country_custom_emoji_id(array $v): string {
    $iso = fox_country_iso2($v);
    static $ids = [
        'DZ'=>'5228772080404673713','EG'=>'5228743673490977536','MA'=>'5228937174652564368','TN'=>'5228714587972449908','LY'=>'5228706126886876021','SD'=>'5226543795536932969',
        'SA'=>'5228974459263662399','AE'=>'5228762867699823043','QA'=>'5228680936903683914','KW'=>'5229020673111766281','BH'=>'5229100967525364396','OM'=>'5226574680646758397','YE'=>'5226859608777176325','IQ'=>'5228888890630224685','JO'=>'5228919964718610547','LB'=>'5228681512429301372','PS'=>'5228730513711182082',
        'US'=>'5228866831678191568','GB'=>'5231464655532075871','DE'=>'5228737776500879312','FR'=>'5228876559779116073','IT'=>'5228904322447715587','ES'=>'5228834752567455425','PT'=>'5229181356428241900','TR'=>'5228925659845242197','RU'=>'5228853994020941586','UA'=>'5228979978296637145',
        'CN'=>'5231429728858024187','JP'=>'5229171752881369793','KR'=>'5231457079209767153','IN'=>'5229086076873748176','PK'=>'5231469328456495469','BD'=>'5229234880310686265','BR'=>'5228878788867142213','CA'=>'5228854045560549475','MX'=>'5228862687034750340','AU'=>'5228897330240960711','NZ'=>'5231490940731927146',
        'NL'=>'5228838214311097338','BE'=>'5231302065250118994','CH'=>'5228684566151050368','SE'=>'5229100130006740930','NO'=>'5229187163224028235','PL'=>'5228849784952994382','RO'=>'5231468692801334930','GR'=>'5231177378054548068','IE'=>'5231479808176696297','ZA'=>'5228892287949352739','NG'=>'5228755931327639059','KE'=>'5231052072383686909','GH'=>'5229191724479297642',
        'VN'=>'5229232930395534095','TH'=>'5231300746695157586','MY'=>'5228758684401676409','PH'=>'5231361434583049965','SG'=>'5229085479873295688','KZ'=>'5229225186569497729','UZ'=>'5228887709514217105','AZ'=>'5228904988167647199','GE'=>'5231390756324780410','AM'=>'5230937478361263474','BY'=>'5228928172401112019',
        'RS'=>'5229048710658273675','HR'=>'5228821296434916547','CZ'=>'5228873845359783565','HU'=>'5231311634437253895','FI'=>'5231468533887543085','DK'=>'5228738626904401832','AT'=>'5231269689786642203','AR'=>'5229131002231665950','CL'=>'5229159748447778431','CO'=>'5230967568902138038','PE'=>'5231420846865656899','UY'=>'5228728864443740854'
    ];
    return $ids[$iso] ?? '';
}
function fox_country_custom_flag_html(array $v): string {
    $id = fox_country_custom_emoji_id($v);
    $flag = fox_country_flag($v);
    return $id !== '' && $flag !== '' ? '<tg-emoji emoji-id="' . $id . '">' . $flag . '</tg-emoji>' : htmlspecialchars($flag, ENT_QUOTES, 'UTF-8');
}
function fox_country_flag(array $v): string {
    $iso = fox_country_iso2($v);
    if ($iso === '') return '';
    return mb_chr(0x1F1E6 + ord($iso[0]) - 65, 'UTF-8') . mb_chr(0x1F1E6 + ord($iso[1]) - 65, 'UTF-8');
}
function fox_country_button_label(array $v): string {
    $name = fox_country_display_name($v);
    $flag = fox_country_flag($v);
    $price = fox_price($v);
    return $name . ($flag !== '' ? ' ' . $flag : '') . ' — ' . ($price > 0 ? fox_usd($price) : 'السعر غير متاح');
}
function fox_country_button_rows(array $countries, int $page, int $pageSize = 40): array {
    $rows = [];
    $row = [];
    $start = max(0, $page) * max(1, $pageSize);
    $end = min(count($countries), $start + max(1, $pageSize));
    for ($i = $start; $i < $end; $i++) {
        $country = $countries[$i];
        if (!is_array($country)) $country = ['name' => (string) $country, 'id' => (string) $country];
        $row[] = [
            'text' => mb_substr(fox_country_button_label($country), 0, 64),
            'callback_data' => 'fox|country|' . $i
        ];
        if (count($row) === 2) {
            $rows[] = $row;
            $row = [];
        }
    }
    if ($row) $rows[] = $row;
    return $rows;
}
function fox_country_id(array $v): string { return (string)fox_val($v,['country_id','country_code','code','id','iso','iso2','country'],''); }
function fox_price(array $v): int {
    foreach(['price_usd_cents','price_minor','amount_minor','cost_minor'] as $k) if(isset($v[$k])&&is_numeric($v[$k])) return max(0,(int)round((float)$v[$k]));
    foreach(['price_usd','price','cost','amount','usd'] as $k) if(isset($v[$k])&&is_numeric($v[$k])) return max(0,(int)round((float)$v[$k]*100));
    return 0;
}
function fox_stock(array $v): string {
    $x=fox_val($v,['stock','stock_count','available_count','count','available','quantity','qty','in_stock'],null);
    if(is_bool($x)) return $x?'متاح':'غير متاح'; return $x===null?'غير محدد':(string)$x;
}
function fox_usd(int $cents): string { return function_exists('wallet_format_display_currency') ? wallet_format_display_currency($cents) : '
function fox_ui(string $text,array $rows,int $chat,int $message,bool $edit=true): void {
    $d=['chat_id'=>$chat,'text'=>$text,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)];
    if($edit){$d['message_id']=$message;bot('editMessageText',$d);}else bot('sendMessage',$d);
}
function fox_back(string $cb): array { return [['text'=>'⬅️ رجوع','callback_data'=>$cb]]; }
function fox_home(int $chat,int $message,bool $edit=true): void {
    fox_ui("🦊 <b>قسم FOX للأرقام</b>\n\nاختر الخدمة:\n📲 أرقام Telegram المؤقتة\n🟢 أرقام WhatsApp\n📂 حزم جلسات Telegram (.session)",[
      [['text'=>'📲 أرقام Telegram','callback_data'=>'fox|servers']],
      [['text'=>'🟢 أرقام WhatsApp','callback_data'=>'fox|countries|wa|0']],
      [['text'=>'📂 حزم جلسات Telegram (.session)','callback_data'=>'fox|countries|session|0']],
      [['text'=>'📋 طلباتي في FOX','callback_data'=>'fox|orders']],fox_back('tobot')
    ],$chat,$message,$edit);
}
function fox_servers(mysqli $db,int $uid,int $chat,int $message): void {
    $r=fox_api('GET','/v1/servers');if(!$r['ok']){fox_ui('❌ '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|home')],$chat,$message);return;}
    $list=fox_list($r['data']);$s=fox_state_get($db,$uid);$s['payload']['servers']=$list;fox_state_set($db,$uid,'servers',$s['payload']);
    $buttons=[];foreach($list as $i=>$v){if(!is_array($v))$v=['id'=>(string)$v,'name'=>(string)$v];$name=(string)fox_val($v,['name','title','label','server','id'],(string)$i);$buttons[]=[['text'=>'🖥 '.mb_substr($name,0,45),'callback_data'=>'fox|server|'.$i]];}
    $buttons[]=fox_back('fox|home');fox_ui('📲 <b>اختر سيرفر Telegram</b>',$buttons,$chat,$message);
}
function fox_countries_load(mysqli $db,int $uid,string $kind,string $server=''): array {
    $path=$kind==='wa'?'/v1/whatsapp/countries':($kind==='session'?'/v1/sessions/countries':'/v1/servers/'.rawurlencode($server).'/countries');
    $r=fox_api('GET',$path);if(!$r['ok'])return ['ok'=>false,'error'=>$r['error']];
    $s=fox_state_get($db,$uid);$s['payload']['kind']=$kind;$s['payload']['server']=$server;$s['payload']['countries']=fox_list($r['data']);fox_state_set($db,$uid,'countries',$s['payload']);
    return ['ok'=>true,'countries'=>$s['payload']['countries']];
}
function fox_countries(mysqli $db,int $uid,int $chat,int $message,string $kind,int $page=0,string $server=''): void {
    $s=fox_state_get($db,$uid);$countries=$s['payload']['countries']??[];
    if(($s['state']??'')!=='countries'||($s['payload']['kind']??'')!==$kind||($kind==='tg'&&($s['payload']['server']??'')!==$server)){
        if($kind==='tg'&&$server==='')$server=(string)($s['payload']['server']??'');
        $loaded=fox_countries_load($db,$uid,$kind,$server);if(!$loaded['ok']){fox_ui('❌ '.htmlspecialchars($loaded['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|home')],$chat,$message);return;}$countries=$loaded['countries'];
    } else if($kind==='tg'&&$server==='') $server=(string)($s['payload']['server']??'');
    $total=count($countries);$size=40;$pages=max(1,(int)ceil($total/$size));$page=max(0,min($page,$pages-1));$buttons=fox_country_button_rows($countries,$page,$size);
    $nav=[];if($page>0)$nav[]=['text'=>'⬅️ السابق','callback_data'=>'fox|countries|'.$kind.'|'.($page-1)];if($page+1<$pages)$nav[]=['text'=>'التالي ➡️','callback_data'=>'fox|countries|'.$kind.'|'.($page+1)];if($nav)$buttons[]=$nav;
    $buttons[]=[['text'=>'🔎 بحث عن دولة','callback_data'=>'fox|search']];$buttons[]=fox_back('fox|home');
    fox_ui("🌍 <b>اختر الدولة</b>\nعدد الدول: {$total} · الصفحة ".($page+1)."/{$pages}",$buttons,$chat,$message);
}
function fox_country(mysqli $db,int $uid,int $chat,int $message,int $index): void {
    $s=fox_state_get($db,$uid);$list=$s['payload']['countries']??[];if(!isset($list[$index])){fox_ui('انتهت صلاحية القائمة. افتح الدول مجددًا.',[fox_back('fox|home')],$chat,$message);return;}
    $c=$list[$index];if(!is_array($c))$c=['name'=>(string)$c,'id'=>(string)$c];$kind=(string)($s['payload']['kind']??'');$price=fox_price($c);$countryCode=fox_country_id($c);
    unset($s['payload']['purchase_started'], $s['payload']['purchase_started_at'], $s['payload']['purchase_started_after_order_id']);$s['payload']['selected']=$c;$s['payload']['price_cents']=$price;$s['payload']['quantity']=1;$s['payload']['wa_terms_accepted']=false;fox_state_set($db,$uid,'selected',$s['payload']);
    $rows=[];
    if($kind==='wa')$rows[]=[['text'=>'أوافق على الشروط وأتابع','callback_data'=>'fox|waaccept']];
    elseif($kind==='session'){$rows[]=[['text'=>'1','callback_data'=>'fox|qty|1'],['text'=>'2','callback_data'=>'fox|qty|2'],['text'=>'3','callback_data'=>'fox|qty|3']];$rows[]=[['text'=>'5','callback_data'=>'fox|qty|5'],['text'=>'10','callback_data'=>'fox|qty|10'],['text'=>'20','callback_data'=>'fox|qty|20']];$rows[]=[['text'=>'إدخال كمية يدويًا','callback_data'=>'fox|qtycustom']];$rows[]=[['text'=>'متابعة إلى التأكيد','callback_data'=>'fox|preview']];}
    else $rows[]=[['text'=>'متابعة إلى التأكيد','callback_data'=>'fox|preview']];
    $rows[]=fox_back('fox|countries|'.$kind.'|0');
    $text=fox_country_custom_flag_html($c)." <b>".htmlspecialchars(fox_country_display_name($c),ENT_QUOTES,'UTF-8')."</b>\nالسعر من المزود: ".fox_usd($price)."\nالمخزون: ".htmlspecialchars(fox_stock($c),ENT_QUOTES,'UTF-8')."\n";
    if($kind==='session')$text.="الكمية: 1\n";
    if($kind==='wa')$text.="\n⚠️ <b>WhatsApp يعمل على Android فقط ولا يوجد استرجاع بعد الشراء.</b> لن يتم الشراء دون موافقتك الصريحة.\n";
    if($price<=0||$countryCode==='')$text.="\n⚠️ السعر غير واضح في رد المزود؛ الشراء متوقف لهذه الدولة حمايةً لرصيدك.";
    else $text.='السعر بالدولار: '.fox_usd($price).'.';
    fox_ui($text,$rows,$chat,$message);
}
function fox_uuid(): string {
    $b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);
    return sprintf('%s-%s-%s-%s-%s',substr($h,0,8),substr($h,8,4),substr($h,12,4),substr($h,16,4),substr($h,20));
}
function fox_debit_and_record(mysqli $db,int $uid,int $amountCents,string $kind,string $server,string $country,string $countryCode,string $ref,int $quantity): string {
    $ledgerKey='fox-order-debit:'.$ref;
    $db->begin_transaction();
    try {
        wallet_apply_in_transaction($db,$uid,$amountCents,'debit',$ledgerKey,'fox_order',$ref,'شراء خدمة FOX');
        $inserted=fox_db($db,"INSERT INTO fox_orders(user_id,kind,server_name,country_name,country_code,client_ref,price_usd_cents,amount_points,wallet_ledger_key,quantity,status) VALUES(?,?,?,?,?,?,?,0,?,?,'submitting')",'isssssisi',[$uid,$kind,$server,$country,$countryCode,$ref,$amountCents,$ledgerKey,$quantity]);
        if($inserted===false) throw new RuntimeException('FOX order insert failed');
        $db->commit();$db->begin_transaction();return $ledgerKey;
    } catch(Throwable $e) {$db->rollback();$db->begin_transaction();throw $e;}
}
function fox_refund(mysqli $db,int $uid,int $amountCents,string $ref): void {
    if($amountCents>0) wallet_change($db,$uid,$amountCents,'refund','fox-order-refund:'.$ref,'fox_order_refund',$ref,'استرجاع طلب FOX المرفوض');
}

function fox_purchase_claim_can_be_released(array $payload, bool $hasAttemptOrder, int $now): bool {
    if ($hasAttemptOrder) return false;
    $startedAt = (int) ($payload['purchase_started_at'] ?? 0);
    return $startedAt <= 0 || ($now - $startedAt) >= 120;
}

function fox_claim_purchase(mysqli $db,int $uid): ?array {
    $db->begin_transaction();
    try {
        $r=fox_db($db,"SELECT state,payload FROM fox_user_state WHERE user_id=? FOR UPDATE",'i',[$uid]);
        if(!is_array($r)||empty($r[0])||$r[0]['state']!=='selected'){$db->rollback();$db->begin_transaction();return null;}
        $p=json_decode((string)$r[0]['payload'],true);
        if(!is_array($p)||!isset($p['selected'])){$db->rollback();$db->begin_transaction();return null;}
        // Capture an order-ID watermark for this exact confirmation attempt.
        // This avoids second-resolution DATETIME collisions with older orders.
        $attemptStarted = !empty($p['purchase_started']);
        $watermark = (int) ($p['purchase_started_after_order_id'] ?? 0);
        if ($attemptStarted && $watermark > 0) {
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND id>? ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'ii', [$uid, $watermark]
            );
        } elseif ($attemptStarted && (int) ($p['purchase_started_at'] ?? 0) > 0) {
            // Compatibility path for claims created by the previous timestamp-based build.
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND created_at>=FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'ii', [$uid, (int) $p['purchase_started_at']]
            );
        } elseif ($attemptStarted) {
            // Legacy claims without an identity cannot safely be reclaimed while any order is open.
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND status NOT IN ('completed','ready','refunded','failed','rejected','cancelled','canceled','expired') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'i', [$uid]
            );
        } else {
            $attemptOrder = [];
        }
        if (!is_array($attemptOrder)) {$db->rollback();$db->begin_transaction();return null;}
        $hasAttemptOrder=!empty($attemptOrder);
        if (!empty($p['purchase_started']) && !fox_purchase_claim_can_be_released($p,$hasAttemptOrder,time())) {
            $db->rollback();$db->begin_transaction();return null;
        }
        if ($hasAttemptOrder) {$db->rollback();$db->begin_transaction();return null;}
        $maxOrder = fox_db($db, "SELECT COALESCE(MAX(id),0) AS max_id FROM fox_orders WHERE user_id=?", 'i', [$uid]);
        if (!is_array($maxOrder) || !isset($maxOrder[0]['max_id'])) {$db->rollback();$db->begin_transaction();return null;}
        unset($p['purchase_started'], $p['purchase_started_at'], $p['purchase_started_after_order_id']);
        $p['purchase_started']=true;
        $p['purchase_started_at']=time();
        $p['purchase_started_after_order_id']=(int) $maxOrder[0]['max_id'];
        $json=json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(fox_db($db,"UPDATE fox_user_state SET payload=? WHERE user_id=?",'si',[$json,$uid])===false){$db->rollback();$db->begin_transaction();return null;}
        $db->commit();$db->begin_transaction();return $p;
    } catch(Throwable $e) {$db->rollback();$db->begin_transaction();return null;}
}


function fox_release_purchase(mysqli $db,int $uid,array $payload): void {
    unset($payload['purchase_started'], $payload['purchase_started_at'], $payload['purchase_started_after_order_id']);
    fox_state_set($db,$uid,'selected',$payload);
}
function fox_admin_notify(string $message): void {
    $admin=(int)(defined('OWNER_ID')?OWNER_ID:0);
    if($admin>0) bot('sendMessage',['chat_id'=>$admin,'text'=>$message,'parse_mode'=>'HTML']);
}
function fox_refresh_country(array $payload): array {
    $kind=(string)($payload['kind']??'');$server=(string)($payload['server']??'');
    $path=$kind==='wa'?'/v1/whatsapp/countries':($kind==='session'?'/v1/sessions/countries':'/v1/servers/'.rawurlencode($server).'/countries');
    $r=fox_api('GET',$path);if(!$r['ok'])return ['ok'=>false,'error'=>$r['error']];
    $wanted=fox_country_id($payload['selected']??[]);$match=null;
    foreach(fox_list($r['data']) as $candidate){if(!is_array($candidate))continue;if(fox_country_id($candidate)===$wanted){$match=$candidate;break;}}
    if($match===null)return ['ok'=>false,'error'=>'الدولة لم تعد متاحة لدى المزود.'];
    $stock=fox_stock($match);if((is_numeric($stock)&&(float)$stock<=0)||$stock==='غير متاح')return ['ok'=>false,'error'=>'نفد مخزون هذه الدولة لدى المزود.'];
    $price=fox_price($match);if($price<=0)return ['ok'=>false,'error'=>'لم يعد السعر متاحًا في رد المزود.'];
    return ['ok'=>true,'country'=>$match,'price_cents'=>$price];
}

function fox_purchase(mysqli $db,int $uid,array $p): array {
    if((string)FOX_LIVE_ORDERS!=='1')return ['ok'=>false,'message'=>'الشراء المباشر متوقف. بعد ضبط المفتاح والتحقق من الأسعار فعّل FOX_LIVE_ORDERS=1 في Railway.'];
    $kind=(string)($p['kind']??'');$c=$p['selected']??null;if(!in_array($kind,['tg','wa','session'],true)||!is_array($c))return ['ok'=>false,'message'=>'نوع الخدمة أو الدولة غير صالح.'];if($kind==='wa'&&empty($p['wa_terms_accepted']))return ['ok'=>false,'message'=>'يجب الموافقة على شروط WhatsApp قبل الشراء.'];
    $server=(string)($p['server']??'');$code=fox_country_id($c);if($code===''){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>'معرّف الدولة غير متاح؛ لم يتم الخصم.'];}
    $fresh=fox_refresh_country($p);if(!$fresh['ok']){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>$fresh['error'].' لم يتم الخصم.'];}
    $oldPrice=(int)($p['price_cents']??0);$unit=(int)$fresh['price_cents'];$c=$fresh['country'];$p['selected']=$c;$p['price_cents']=$unit;
    if($oldPrice!==$unit){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'refresh'=>true,'message'=>'تغيّر سعر الدولة إلى '.fox_usd($unit).'. راجع المعاينة وأكد من جديد؛ لم يتم الخصم.'];}
    $qty=$kind==='session'?max(1,min(20,(int)($p['quantity']??1))):1;if($unit<=0){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>'السعر غير متاح؛ لم يتم الخصم.'];}
    $total=$unit*$qty;$ref=fox_uuid();$country=fox_country_display_name($c);
    try { fox_debit_and_record($db,$uid,$total,$kind,$server,$country,$code,$ref,$qty); }
    catch(DomainException $e) { fox_release_purchase($db,$uid,$p); return ['ok'=>false,'message'=>'رصيد الدولار غير كافٍ. السعر: '.fox_usd($total)]; }
    catch(Throwable $e) { fox_release_purchase($db,$uid,$p); return ['ok'=>false,'message'=>'تعذر إنشاء خصم وسجل آمنين؛ لم يُرسل طلب شراء للمزود.']; }
    if($kind==='tg'){$path='/v1/servers/'.rawurlencode($server).'/buy';$body=['country'=>$code,'client_ref'=>$ref];}
    elseif($kind==='wa'){$path='/v1/whatsapp/buy';$body=['country_id'=>$code,'accept_terms'=>1,'client_ref'=>$ref];}
    elseif($kind==='session'){$path='/v1/sessions/buy';$body=['country'=>$code,'quantity'=>$qty,'client_ref'=>$ref];}
    else return ['ok'=>false,'message'=>'نوع الخدمة غير مدعوم.'];
    $r=fox_api('POST',$path,$body);
    if(!$r['ok']){
        if(!empty($r['ambiguous'])){fox_db($db,"UPDATE fox_orders SET status='review',provider_payload=? WHERE client_ref=?",'ss',[json_encode($r,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();fox_admin_notify('⚠️ <b>طلب FOX يحتاج مراجعة</b>\nالمستخدم: '.$uid.'\nالمرجع: <code>'.$ref.'</code>\nالمبلغ المحجوز: '.fox_usd($total));return ['ok'=>false,'message'=>'نتيجة الشراء غير مؤكدة؛ عُلّق الطلب للمراجعة ولن يعاد إرساله. المرجع: '.$ref];}
        fox_refund($db,$uid,$total,$ref);fox_db($db,"UPDATE fox_orders SET status='refunded',provider_payload=? WHERE client_ref=?",'ss',[json_encode($r,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();
        return ['ok'=>false,'message'=>'رفض المزود الطلب وأُعيد رصيدك. السبب: '.$r['error']];
    }
    $d=$r['data'];$nested=is_array($d['data']??null)?$d['data']:(is_array($d['order']??null)?$d['order']:[]);if(is_array($nested['order']??null))$nested=$nested['order'];
    $oid=(string)fox_val($d,['order_id','id','activation_id','request_id'],fox_val($nested,['order_id','id','activation_id','request_id'],''));
    $phone=(string)fox_val($d,['phone_number','phone','number','msisdn'],fox_val($nested,['phone_number','phone','number','msisdn'],''));
    $status=strtolower((string)fox_val($d,['status','state','order_status'],fox_val($nested,['status','state'],'pending')));
    if($oid===''){fox_db($db,"UPDATE fox_orders SET status='review',provider_payload=? WHERE client_ref=?",'ss',[json_encode($d,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();fox_admin_notify('⚠️ <b>FOX: استجابة شراء بلا رقم طلب</b>\nالمستخدم: '.$uid.'\nالمرجع: <code>'.$ref.'</code>\nالمبلغ: '.fox_usd($total));return ['ok'=>true,'message'=>'أُرسل الطلب لكن المزود لم يرجع رقم طلب واضحًا. أُحيل للمراجعة. المرجع: '.$ref];}
    fox_db($db,"UPDATE fox_orders SET provider_order_id=?,phone_number=?,status=?,provider_payload=? WHERE client_ref=?",'sssss',[$oid,$phone,$status,json_encode($d,JSON_UNESCAPED_UNICODE),$ref]);
    $db->commit();$db->begin_transaction();
    fox_admin_notify('🦊 <b>طلب FOX جديد</b>\nالمستخدم: '.$uid.'\nالخدمة: '.htmlspecialchars($kind,ENT_QUOTES,'UTF-8').'\nالدولة: '.htmlspecialchars($country,ENT_QUOTES,'UTF-8').'\nرقم الطلب: <code>'.$oid.'</code>\nالمبلغ: '.fox_usd($total));
    return ['ok'=>true,'message'=>'تم إنشاء طلب FOX بنجاح. رقم الطلب: '.$oid.($phone!==''?" · الرقم: ".$phone:'')." · الحالة: ".$status." · السعر: ".fox_usd($total).""];
}
function fox_orders(mysqli $db,int $uid,int $chat,int $message): void {
    $r=fox_db($db,"SELECT id,kind,country_name,price_usd_cents,status FROM fox_orders WHERE user_id=? ORDER BY id DESC LIMIT 15",'i',[$uid]);$buttons=[];$text="📋 <b>طلبات FOX الأخيرة</b>\n";
    if(is_array($r))foreach($r as $o){$buttons[]=[['text'=>mb_substr(strtoupper($o['kind']).' · '.$o['country_name'].' · '.$o['status'],0,60),'callback_data'=>'fox|order|'.$o['id']]];$text.="\n#".$o['id'].' · '.htmlspecialchars($o['country_name'],ENT_QUOTES,'UTF-8').' · '.fox_usd((int)$o['price_usd_cents']).' · '.htmlspecialchars($o['status'],ENT_QUOTES,'UTF-8');}
    if(!$r)$text.="\nلا توجد طلبات بعد.";$buttons[]=fox_back('fox|home');fox_ui($text,$buttons,$chat,$message);
}
function fox_order(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);if(!is_array($r)||empty($r[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}$o=$r[0];$kind=$o['kind'];
    if($o['provider_order_id']!==''){
        $prefix=$kind==='wa'?'/v1/whatsapp/orders/':($kind==='session'?'/v1/sessions/orders/':'/v1/orders/');$fresh=fox_api('GET',$prefix.rawurlencode($o['provider_order_id']));
        if($fresh['ok']){$d=$fresh['data'];$n=is_array($d['data']??null)?$d['data']:(is_array($d['order']??null)?$d['order']:[]);if(is_array($n['order']??null))$n=$n['order'];$st=strtolower((string)fox_val($d,['status','state'],fox_val($n,['status','state'],$o['status'])));$ph=(string)fox_val($d,['phone_number','phone','number','msisdn'],fox_val($n,['phone_number','phone','number','msisdn'],$o['phone_number']));fox_db($db,"UPDATE fox_orders SET status=?,phone_number=?,provider_payload=? WHERE id=?",'sssi',[$st,$ph,json_encode($d,JSON_UNESCAPED_UNICODE),$id]);$db->commit();$db->begin_transaction();$o['status']=$st;$o['phone_number']=$ph;}
    }
    $text="🧾 <b>طلب FOX #".$id."</b>\nالدولة: ".htmlspecialchars($o['country_name'],ENT_QUOTES,'UTF-8')."\nالحالة: ".htmlspecialchars($o['status'],ENT_QUOTES,'UTF-8')."\n";
    if($o['phone_number']!=='')$text.="الرقم: <code>".htmlspecialchars($o['phone_number'],ENT_QUOTES,'UTF-8')."</code>\n";$text.='المبلغ: '.fox_usd((int)$o['price_usd_cents']);
    $b=[];if($o['provider_order_id']===''&&in_array($o['status'],['review','submitting'],true))$b[]=[['text'=>'🔎 مطابقة مرجع الطلب مع FOX','callback_data'=>'fox|reconcile|'.$id]];if($kind==='tg'||$kind==='wa')$b[]=[['text'=>'🔐 جلب كود التفعيل','callback_data'=>'fox|code|'.$id]];if($kind==='session'&&strtolower($o['status'])==='ready')$b[]=[['text'=>'📦 تنزيل ZIP','callback_data'=>'fox|download|'.$id]];$b[]=[['text'=>'🔄 تحديث الحالة','callback_data'=>'fox|order|'.$id]];$b[]=fox_back('fox|orders');fox_ui($text,$b,$chat,$message);
}


function fox_reconcile_order(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $rows=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);
    if(!is_array($rows)||empty($rows[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}
    $o=$rows[0];if($o['provider_order_id']!==''){fox_order($db,$uid,$chat,$message,$id);return;}
    $path=$o['kind']==='wa'?'/v1/whatsapp/orders':($o['kind']==='session'?'/v1/sessions/orders':'/v1/orders');
    $r=fox_api('GET',$path);
    if(!$r['ok']){fox_ui('تعذر التحقق من الطلب لدى FOX: '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $match=null;
    foreach(fox_list($r['data']) as $candidate){
        if(!is_array($candidate))continue;
        $nested=is_array($candidate['data']??null)?$candidate['data']:(is_array($candidate['order']??null)?$candidate['order']:$candidate);
        if(is_array($nested['order']??null))$nested=$nested['order'];
        $ref=(string)fox_val($candidate,['client_ref','client_reference','reference'],fox_val($nested,['client_ref','client_reference','reference'],''));
        if($ref!==''&&hash_equals((string)$o['client_ref'],$ref)){$match=$nested;break;}
    }
    if($match===null){fox_ui('لم يظهر المرجع في آخر 50 طلبًا لدى FOX حتى الآن. بقي الطلب معلّقًا للمراجعة؛ لم نعد الإرسال ولم نُرجع الرصيد لأن النتيجة غير محسومة.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $oid=(string)fox_val($match,['order_id','id','activation_id','request_id'],'');
    $phone=(string)fox_val($match,['phone_number','phone','number','msisdn'],'');
    $status=strtolower((string)fox_val($match,['status','state','order_status'],'review'));
    fox_db($db,"UPDATE fox_orders SET provider_order_id=?,phone_number=?,status=?,provider_payload=? WHERE id=?",'ssssi',[$oid,$phone,$status,json_encode($match,JSON_UNESCAPED_UNICODE),$id]);
    $db->commit();$db->begin_transaction();
    fox_order($db,$uid,$chat,$message,$id);
}

function fox_code_rate_allowed(mysqli $db): bool {
    $db->begin_transaction();
    try {
        $r=fox_db($db,"SELECT payload FROM fox_user_state WHERE user_id=0 FOR UPDATE");
        $p=(is_array($r)&&!empty($r[0]))?json_decode((string)$r[0]['payload'],true):[];
        $last=(int)($p['global_code_last_at']??0);
        if($last>0 && time()-$last<3){$db->rollback();$db->begin_transaction();return false;}
        $json=json_encode(['global_code_last_at'=>time()]);
        if(is_array($r)&&!empty($r[0])) {$saved=fox_db($db,"UPDATE fox_user_state SET state='rate_limit',payload=? WHERE user_id=0",'s',[$json]);}
        else {$saved=fox_db($db,"INSERT INTO fox_user_state(user_id,state,payload) VALUES(0,'rate_limit',?)",'s',[$json]);}
        if($saved===false){$db->rollback();$db->begin_transaction();return false;}
        $db->commit();$db->begin_transaction();return true;
    } catch(Throwable $e){$db->rollback();$db->begin_transaction();return false;}
}

function fox_code(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);if(!is_array($r)||empty($r[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}$o=$r[0];
    if($o['provider_order_id']===''){fox_ui('الطلب قيد المراجعة ولا يملك رقم مزود بعد.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    if($o['last_code_check']&&time()-strtotime($o['last_code_check'])<3){fox_ui('انتظر 3 ثوانٍ على الأقل قبل طلب الكود مجددًا.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    if(!fox_code_rate_allowed($db)){fox_ui('انتظر 3 ثوانٍ على الأقل بين طلبات الأكواد.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    fox_db($db,"UPDATE fox_orders SET last_code_check=NOW() WHERE id=?",'i',[$id]);$db->commit();$db->begin_transaction();
    $prefix=$o['kind']==='wa'?'/v1/whatsapp/orders/':'/v1/orders/';$r=fox_api('GET',$prefix.rawurlencode($o['provider_order_id']).'/code');
    if(!$r['ok']){fox_ui('تعذر جلب الكود: '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $d=$r['data'];$n=is_array($d['data']??null)?$d['data']:(is_array($d['sms']??null)?$d['sms']:[]);if(is_array($n['sms']??null))$n=$n['sms'];$code=(string)fox_val($d,['code','activation_code','otp','sms_code'],fox_val($n,['code','activation_code','otp','sms_code'],''));
    fox_ui($code!==''?"🔐 <b>كود التفعيل:</b>\n<code>".htmlspecialchars($code,ENT_QUOTES,'UTF-8').'</code>':'لم يصل الكود بعد. حاول لاحقًا.',[fox_back('fox|order|'.$id)],$chat,$message);
}
function fox_download(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT provider_order_id,status FROM fox_orders WHERE id=? AND user_id=? AND kind='session' LIMIT 1",'ii',[$id,$uid]);
    if(!is_array($r)||empty($r[0])||$r[0]['provider_order_id']===''){fox_ui('طلب الجلسة غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}
    if(strtolower($r[0]['status'])!=='ready'){fox_ui('ملف ZIP لم يصبح جاهزًا بعد. حدّث الحالة لاحقًا.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $url=rtrim(FOX_BASE_URL,'/').'/v1/sessions/orders/'.rawurlencode($r[0]['provider_order_id']).'/download';$ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-API-Key: '.trim((string)FOX_API_KEY),'Accept: application/zip, application/octet-stream'],CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>60,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $bytes=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if($bytes===false||$status<200||$status>=300||substr((string)$bytes,0,2)!=='PK'){fox_ui('تعذر تنزيل ZIP الآن: '.htmlspecialchars($err?:('HTTP '.$status),ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $tmp=tempnam(sys_get_temp_dir(),'fox_session_');if($tmp===false||file_put_contents($tmp,$bytes)===false){if($tmp)@unlink($tmp);fox_ui('تعذر تجهيز الملف للتسليم.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    bot('sendDocument',['chat_id'=>$chat,'document'=>new CURLFile($tmp,'application/zip','telegram-sessions-'.$id.'.zip'),'caption'=>'📦 حزمة جلسات Telegram جاهزة.']);@unlink($tmp);
}
function fox_handle(mysqli $db,$rshq,int $chat,int $message,int $uid,?string $data,?string $text,?string $callbackId=null): bool {
    if($data!==null&&str_starts_with($data,'fox|')){
        if($callbackId)bot('answerCallbackQuery',['callback_query_id'=>$callbackId]);$p=explode('|',$data);$a=$p[1]??'';
        if($a==='home'){fox_home($chat,$message);return true;}
        if($a==='servers'){fox_servers($db,$uid,$chat,$message);return true;}
        if($a==='server'){$s=fox_state_get($db,$uid);$list=$s['payload']['servers']??[];$i=(int)($p[2]??-1);if(!isset($list[$i])){fox_ui('انتهت صلاحية قائمة السيرفرات.',[fox_back('fox|servers')],$chat,$message);return true;}$v=$list[$i];if(!is_array($v))$v=['id'=>(string)$v];$server=(string)fox_val($v,['server','server_id','id','code','name'],'');fox_countries($db,$uid,$chat,$message,'tg',0,$server);return true;}
        if($a==='countries'){$s=fox_state_get($db,$uid);$server=(string)($s['payload']['server']??'');fox_countries($db,$uid,$chat,$message,(string)($p[2]??'tg'),(int)($p[3]??0),$server);return true;}
        if($a==='country'){fox_country($db,$uid,$chat,$message,(int)($p[2]??-1));return true;}
        if($a==='search'){$s=fox_state_get($db,$uid);fox_state_set($db,$uid,'search',$s['payload']);fox_ui('أرسل اسم الدولة أو جزءًا منه للبحث:',[fox_back('fox|home')],$chat,$message);return true;}
        if($a==='qty'){$s=fox_state_get($db,$uid);$s['payload']['quantity']=max(1,min(20,(int)($p[2]??1)));fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تحديد الكمية: '.$s['payload']['quantity'],[[['text'=>'متابعة','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message);return true;}
        if($a==='qtycustom'){$s=fox_state_get($db,$uid);fox_state_set($db,$uid,'qty_custom',$s['payload']);fox_ui('أرسل كمية من 1 إلى 20:',[fox_back('fox|home')],$chat,$message);return true;}
        if($a==='waaccept'){$s=fox_state_get($db,$uid);$s['payload']['wa_terms_accepted']=true;fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تسجيل موافقتك. تابع إلى المعاينة.',[[['text'=>'معاينة وتأكيد الشراء','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message);return true;}
        if($a==='preview'){$s=fox_state_get($db,$uid);$v=$s['payload'];$kind=(string)($v['kind']??'');if(!isset($v['selected'])||(int)($v['price_cents']??0)<=0||fox_country_id($v['selected'])===''){fox_ui('الدولة أو السعر غير صالحين؛ أعد فتح القائمة.',[fox_back('fox|home')],$chat,$message);return true;}if($kind==='wa' && empty($v['wa_terms_accepted'])){fox_ui('يجب الموافقة على تحذير WhatsApp أولًا.',[[['text'=>'أوافق على الشروط','callback_data'=>'fox|waaccept']],fox_back('fox|home')],$chat,$message);return true;}$q=$kind==='session'?max(1,min(20,(int)($v['quantity']??1))):1;$total=(int)$v['price_cents']*$q;$amount=$total;$bal=wallet_balance($db,$uid);$body="🧾 <b>مراجعة طلب FOX</b>\nالخدمة: ".htmlspecialchars($kind,ENT_QUOTES,'UTF-8')."\nالدولة: ".htmlspecialchars(fox_country_display_name($v['selected']),ENT_QUOTES,'UTF-8')."\nالكمية: {$q}\nتكلفة المزود: ".fox_usd($total)."\nالسعر: ".fox_usd($amount)."\nرصيدك: ".fox_usd($bal)."";fox_ui($body,[[['text'=>'✅ تأكيد الشراء','callback_data'=>'fox|confirm']],[['text'=>'إلغاء','callback_data'=>'fox|home']]],$chat,$message);return true;}
        if($a==='confirm'&&(string)FOX_LIVE_ORDERS!=='1'){fox_ui('الشراء المباشر متوقف حاليًا. لم يتم خصم أي رصيد. فعّل FOX_LIVE_ORDERS=1 في Railway بعد ضبط المفتاح والتحقق من الأسعار.',[[['text'=>'العودة للقسم','callback_data'=>'fox|home']]],$chat,$message);return true;}
        if($a==='confirm'){$claimed=fox_claim_purchase($db,$uid);if($claimed===null){fox_ui('تم استلام تأكيد هذا الطلب مسبقًا أو انتهت صلاحيته. افتح قسم طلباتي للتحقق، ولن نرسل عملية شراء ثانية.',[[['text'=>'📋 طلباتي','callback_data'=>'fox|orders']],fox_back('fox|home')],$chat,$message);return true;}$res=fox_purchase($db,$uid,$claimed);$buttons=[];if(!empty($res['refresh']))$buttons[]=[['text'=>'🔄 إعادة معاينة السعر','callback_data'=>'fox|preview']];$buttons[]=[['text'=>'📋 طلباتي','callback_data'=>'fox|orders']];$buttons[]=fox_back('fox|home');fox_ui(($res['ok']?'✅ ':'❌ ').htmlspecialchars($res['message'],ENT_QUOTES,'UTF-8'),$buttons,$chat,$message);return true;}
        if($a==='orders'){fox_orders($db,$uid,$chat,$message);return true;}
        if($a==='order'){fox_order($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='reconcile'){fox_reconcile_order($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='code'){fox_code($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='download'){fox_download($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        return true;
    }
    if($text!==null&&$uid>0){$s=fox_state_get($db,$uid);if($s['state']==='search'){$needle=mb_strtolower(trim($text));$hits=[];foreach(($s['payload']['countries']??[]) as $i=>$c){if(!is_array($c))$c=['name'=>(string)$c];if(mb_strpos(mb_strtolower(fox_country_display_name($c)),$needle)!==false)$hits[]=[['text'=>mb_substr(fox_country_display_name($c),0,50),'callback_data'=>'fox|country|'.$i]];}$hits=array_slice($hits,0,40);$hits[]=fox_back('fox|home');fox_state_set($db,$uid,'countries',$s['payload']);fox_ui($hits?'نتائج البحث عن: '.htmlspecialchars($text,ENT_QUOTES,'UTF-8'):'لم أجد دولة بهذا الاسم.',$hits,$chat,$message,false);return true;}
        if($s['state']==='qty_custom'){if(!preg_match('/^\d{1,2}$/',trim($text))||(int)$text<1||(int)$text>20){fox_ui('الكمية يجب أن تكون من 1 إلى 20.',[fox_back('fox|home')],$chat,$message,false);return true;}$s['payload']['quantity']=(int)$text;fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تحديد الكمية: '.(int)$text,[[['text'=>'متابعة','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message,false);return true;}}
    return false;
}
.number_format($cents/100,2,'.',''); }
function fox_ui(string $text,array $rows,int $chat,int $message,bool $edit=true): void {
    $d=['chat_id'=>$chat,'text'=>$text,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)];
    if($edit){$d['message_id']=$message;bot('editMessageText',$d);}else bot('sendMessage',$d);
}
function fox_back(string $cb): array { return [['text'=>'⬅️ رجوع','callback_data'=>$cb]]; }
function fox_home(int $chat,int $message,bool $edit=true): void {
    fox_ui("🦊 <b>قسم FOX للأرقام</b>\n\nاختر الخدمة:\n📲 أرقام Telegram المؤقتة\n🟢 أرقام WhatsApp\n📂 حزم جلسات Telegram (.session)",[
      [['text'=>'📲 أرقام Telegram','callback_data'=>'fox|servers']],
      [['text'=>'🟢 أرقام WhatsApp','callback_data'=>'fox|countries|wa|0']],
      [['text'=>'📂 حزم جلسات Telegram (.session)','callback_data'=>'fox|countries|session|0']],
      [['text'=>'📋 طلباتي في FOX','callback_data'=>'fox|orders']],fox_back('tobot')
    ],$chat,$message,$edit);
}
function fox_servers(mysqli $db,int $uid,int $chat,int $message): void {
    $r=fox_api('GET','/v1/servers');if(!$r['ok']){fox_ui('❌ '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|home')],$chat,$message);return;}
    $list=fox_list($r['data']);$s=fox_state_get($db,$uid);$s['payload']['servers']=$list;fox_state_set($db,$uid,'servers',$s['payload']);
    $buttons=[];foreach($list as $i=>$v){if(!is_array($v))$v=['id'=>(string)$v,'name'=>(string)$v];$name=(string)fox_val($v,['name','title','label','server','id'],(string)$i);$buttons[]=[['text'=>'🖥 '.mb_substr($name,0,45),'callback_data'=>'fox|server|'.$i]];}
    $buttons[]=fox_back('fox|home');fox_ui('📲 <b>اختر سيرفر Telegram</b>',$buttons,$chat,$message);
}
function fox_countries_load(mysqli $db,int $uid,string $kind,string $server=''): array {
    $path=$kind==='wa'?'/v1/whatsapp/countries':($kind==='session'?'/v1/sessions/countries':'/v1/servers/'.rawurlencode($server).'/countries');
    $r=fox_api('GET',$path);if(!$r['ok'])return ['ok'=>false,'error'=>$r['error']];
    $s=fox_state_get($db,$uid);$s['payload']['kind']=$kind;$s['payload']['server']=$server;$s['payload']['countries']=fox_list($r['data']);fox_state_set($db,$uid,'countries',$s['payload']);
    return ['ok'=>true,'countries'=>$s['payload']['countries']];
}
function fox_countries(mysqli $db,int $uid,int $chat,int $message,string $kind,int $page=0,string $server=''): void {
    $s=fox_state_get($db,$uid);$countries=$s['payload']['countries']??[];
    if(($s['state']??'')!=='countries'||($s['payload']['kind']??'')!==$kind||($kind==='tg'&&($s['payload']['server']??'')!==$server)){
        if($kind==='tg'&&$server==='')$server=(string)($s['payload']['server']??'');
        $loaded=fox_countries_load($db,$uid,$kind,$server);if(!$loaded['ok']){fox_ui('❌ '.htmlspecialchars($loaded['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|home')],$chat,$message);return;}$countries=$loaded['countries'];
    } else if($kind==='tg'&&$server==='') $server=(string)($s['payload']['server']??'');
    $total=count($countries);$size=40;$pages=max(1,(int)ceil($total/$size));$page=max(0,min($page,$pages-1));$buttons=fox_country_button_rows($countries,$page,$size);
    $nav=[];if($page>0)$nav[]=['text'=>'⬅️ السابق','callback_data'=>'fox|countries|'.$kind.'|'.($page-1)];if($page+1<$pages)$nav[]=['text'=>'التالي ➡️','callback_data'=>'fox|countries|'.$kind.'|'.($page+1)];if($nav)$buttons[]=$nav;
    $buttons[]=[['text'=>'🔎 بحث عن دولة','callback_data'=>'fox|search']];$buttons[]=fox_back('fox|home');
    fox_ui("🌍 <b>اختر الدولة</b>\nعدد الدول: {$total} · الصفحة ".($page+1)."/{$pages}",$buttons,$chat,$message);
}
function fox_country(mysqli $db,int $uid,int $chat,int $message,int $index): void {
    $s=fox_state_get($db,$uid);$list=$s['payload']['countries']??[];if(!isset($list[$index])){fox_ui('انتهت صلاحية القائمة. افتح الدول مجددًا.',[fox_back('fox|home')],$chat,$message);return;}
    $c=$list[$index];if(!is_array($c))$c=['name'=>(string)$c,'id'=>(string)$c];$kind=(string)($s['payload']['kind']??'');$price=fox_price($c);$countryCode=fox_country_id($c);
    unset($s['payload']['purchase_started'], $s['payload']['purchase_started_at'], $s['payload']['purchase_started_after_order_id']);$s['payload']['selected']=$c;$s['payload']['price_cents']=$price;$s['payload']['quantity']=1;$s['payload']['wa_terms_accepted']=false;fox_state_set($db,$uid,'selected',$s['payload']);
    $rows=[];
    if($kind==='wa')$rows[]=[['text'=>'أوافق على الشروط وأتابع','callback_data'=>'fox|waaccept']];
    elseif($kind==='session'){$rows[]=[['text'=>'1','callback_data'=>'fox|qty|1'],['text'=>'2','callback_data'=>'fox|qty|2'],['text'=>'3','callback_data'=>'fox|qty|3']];$rows[]=[['text'=>'5','callback_data'=>'fox|qty|5'],['text'=>'10','callback_data'=>'fox|qty|10'],['text'=>'20','callback_data'=>'fox|qty|20']];$rows[]=[['text'=>'إدخال كمية يدويًا','callback_data'=>'fox|qtycustom']];$rows[]=[['text'=>'متابعة إلى التأكيد','callback_data'=>'fox|preview']];}
    else $rows[]=[['text'=>'متابعة إلى التأكيد','callback_data'=>'fox|preview']];
    $rows[]=fox_back('fox|countries|'.$kind.'|0');
    $text=fox_country_custom_flag_html($c)." <b>".htmlspecialchars(fox_country_display_name($c),ENT_QUOTES,'UTF-8')."</b>\nالسعر من المزود: ".fox_usd($price)."\nالمخزون: ".htmlspecialchars(fox_stock($c),ENT_QUOTES,'UTF-8')."\n";
    if($kind==='session')$text.="الكمية: 1\n";
    if($kind==='wa')$text.="\n⚠️ <b>WhatsApp يعمل على Android فقط ولا يوجد استرجاع بعد الشراء.</b> لن يتم الشراء دون موافقتك الصريحة.\n";
    if($price<=0||$countryCode==='')$text.="\n⚠️ السعر غير واضح في رد المزود؛ الشراء متوقف لهذه الدولة حمايةً لرصيدك.";
    else $text.='السعر بالدولار: '.fox_usd($price).'.';
    fox_ui($text,$rows,$chat,$message);
}
function fox_uuid(): string {
    $b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);
    return sprintf('%s-%s-%s-%s-%s',substr($h,0,8),substr($h,8,4),substr($h,12,4),substr($h,16,4),substr($h,20));
}
function fox_debit_and_record(mysqli $db,int $uid,int $amountCents,string $kind,string $server,string $country,string $countryCode,string $ref,int $quantity): string {
    $ledgerKey='fox-order-debit:'.$ref;
    $db->begin_transaction();
    try {
        wallet_apply_in_transaction($db,$uid,$amountCents,'debit',$ledgerKey,'fox_order',$ref,'شراء خدمة FOX');
        $inserted=fox_db($db,"INSERT INTO fox_orders(user_id,kind,server_name,country_name,country_code,client_ref,price_usd_cents,amount_points,wallet_ledger_key,quantity,status) VALUES(?,?,?,?,?,?,?,0,?,?,'submitting')",'isssssisi',[$uid,$kind,$server,$country,$countryCode,$ref,$amountCents,$ledgerKey,$quantity]);
        if($inserted===false) throw new RuntimeException('FOX order insert failed');
        $db->commit();$db->begin_transaction();return $ledgerKey;
    } catch(Throwable $e) {$db->rollback();$db->begin_transaction();throw $e;}
}
function fox_refund(mysqli $db,int $uid,int $amountCents,string $ref): void {
    if($amountCents>0) wallet_change($db,$uid,$amountCents,'refund','fox-order-refund:'.$ref,'fox_order_refund',$ref,'استرجاع طلب FOX المرفوض');
}

function fox_purchase_claim_can_be_released(array $payload, bool $hasAttemptOrder, int $now): bool {
    if ($hasAttemptOrder) return false;
    $startedAt = (int) ($payload['purchase_started_at'] ?? 0);
    return $startedAt <= 0 || ($now - $startedAt) >= 120;
}

function fox_claim_purchase(mysqli $db,int $uid): ?array {
    $db->begin_transaction();
    try {
        $r=fox_db($db,"SELECT state,payload FROM fox_user_state WHERE user_id=? FOR UPDATE",'i',[$uid]);
        if(!is_array($r)||empty($r[0])||$r[0]['state']!=='selected'){$db->rollback();$db->begin_transaction();return null;}
        $p=json_decode((string)$r[0]['payload'],true);
        if(!is_array($p)||!isset($p['selected'])){$db->rollback();$db->begin_transaction();return null;}
        // Capture an order-ID watermark for this exact confirmation attempt.
        // This avoids second-resolution DATETIME collisions with older orders.
        $attemptStarted = !empty($p['purchase_started']);
        $watermark = (int) ($p['purchase_started_after_order_id'] ?? 0);
        if ($attemptStarted && $watermark > 0) {
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND id>? ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'ii', [$uid, $watermark]
            );
        } elseif ($attemptStarted && (int) ($p['purchase_started_at'] ?? 0) > 0) {
            // Compatibility path for claims created by the previous timestamp-based build.
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND created_at>=FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'ii', [$uid, (int) $p['purchase_started_at']]
            );
        } elseif ($attemptStarted) {
            // Legacy claims without an identity cannot safely be reclaimed while any order is open.
            $attemptOrder = fox_db($db,
                "SELECT id FROM fox_orders WHERE user_id=? AND status NOT IN ('completed','ready','refunded','failed','rejected','cancelled','canceled','expired') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                'i', [$uid]
            );
        } else {
            $attemptOrder = [];
        }
        if (!is_array($attemptOrder)) {$db->rollback();$db->begin_transaction();return null;}
        $hasAttemptOrder=!empty($attemptOrder);
        if (!empty($p['purchase_started']) && !fox_purchase_claim_can_be_released($p,$hasAttemptOrder,time())) {
            $db->rollback();$db->begin_transaction();return null;
        }
        if ($hasAttemptOrder) {$db->rollback();$db->begin_transaction();return null;}
        $maxOrder = fox_db($db, "SELECT COALESCE(MAX(id),0) AS max_id FROM fox_orders WHERE user_id=?", 'i', [$uid]);
        if (!is_array($maxOrder) || !isset($maxOrder[0]['max_id'])) {$db->rollback();$db->begin_transaction();return null;}
        unset($p['purchase_started'], $p['purchase_started_at'], $p['purchase_started_after_order_id']);
        $p['purchase_started']=true;
        $p['purchase_started_at']=time();
        $p['purchase_started_after_order_id']=(int) $maxOrder[0]['max_id'];
        $json=json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(fox_db($db,"UPDATE fox_user_state SET payload=? WHERE user_id=?",'si',[$json,$uid])===false){$db->rollback();$db->begin_transaction();return null;}
        $db->commit();$db->begin_transaction();return $p;
    } catch(Throwable $e) {$db->rollback();$db->begin_transaction();return null;}
}


function fox_release_purchase(mysqli $db,int $uid,array $payload): void {
    unset($payload['purchase_started'], $payload['purchase_started_at'], $payload['purchase_started_after_order_id']);
    fox_state_set($db,$uid,'selected',$payload);
}
function fox_admin_notify(string $message): void {
    $admin=(int)(defined('OWNER_ID')?OWNER_ID:0);
    if($admin>0) bot('sendMessage',['chat_id'=>$admin,'text'=>$message,'parse_mode'=>'HTML']);
}
function fox_refresh_country(array $payload): array {
    $kind=(string)($payload['kind']??'');$server=(string)($payload['server']??'');
    $path=$kind==='wa'?'/v1/whatsapp/countries':($kind==='session'?'/v1/sessions/countries':'/v1/servers/'.rawurlencode($server).'/countries');
    $r=fox_api('GET',$path);if(!$r['ok'])return ['ok'=>false,'error'=>$r['error']];
    $wanted=fox_country_id($payload['selected']??[]);$match=null;
    foreach(fox_list($r['data']) as $candidate){if(!is_array($candidate))continue;if(fox_country_id($candidate)===$wanted){$match=$candidate;break;}}
    if($match===null)return ['ok'=>false,'error'=>'الدولة لم تعد متاحة لدى المزود.'];
    $stock=fox_stock($match);if((is_numeric($stock)&&(float)$stock<=0)||$stock==='غير متاح')return ['ok'=>false,'error'=>'نفد مخزون هذه الدولة لدى المزود.'];
    $price=fox_price($match);if($price<=0)return ['ok'=>false,'error'=>'لم يعد السعر متاحًا في رد المزود.'];
    return ['ok'=>true,'country'=>$match,'price_cents'=>$price];
}

function fox_purchase(mysqli $db,int $uid,array $p): array {
    if((string)FOX_LIVE_ORDERS!=='1')return ['ok'=>false,'message'=>'الشراء المباشر متوقف. بعد ضبط المفتاح والتحقق من الأسعار فعّل FOX_LIVE_ORDERS=1 في Railway.'];
    $kind=(string)($p['kind']??'');$c=$p['selected']??null;if(!in_array($kind,['tg','wa','session'],true)||!is_array($c))return ['ok'=>false,'message'=>'نوع الخدمة أو الدولة غير صالح.'];if($kind==='wa'&&empty($p['wa_terms_accepted']))return ['ok'=>false,'message'=>'يجب الموافقة على شروط WhatsApp قبل الشراء.'];
    $server=(string)($p['server']??'');$code=fox_country_id($c);if($code===''){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>'معرّف الدولة غير متاح؛ لم يتم الخصم.'];}
    $fresh=fox_refresh_country($p);if(!$fresh['ok']){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>$fresh['error'].' لم يتم الخصم.'];}
    $oldPrice=(int)($p['price_cents']??0);$unit=(int)$fresh['price_cents'];$c=$fresh['country'];$p['selected']=$c;$p['price_cents']=$unit;
    if($oldPrice!==$unit){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'refresh'=>true,'message'=>'تغيّر سعر الدولة إلى '.fox_usd($unit).'. راجع المعاينة وأكد من جديد؛ لم يتم الخصم.'];}
    $qty=$kind==='session'?max(1,min(20,(int)($p['quantity']??1))):1;if($unit<=0){fox_release_purchase($db,$uid,$p);return ['ok'=>false,'message'=>'السعر غير متاح؛ لم يتم الخصم.'];}
    $total=$unit*$qty;$ref=fox_uuid();$country=fox_country_display_name($c);
    try { fox_debit_and_record($db,$uid,$total,$kind,$server,$country,$code,$ref,$qty); }
    catch(DomainException $e) { fox_release_purchase($db,$uid,$p); return ['ok'=>false,'message'=>'رصيد الدولار غير كافٍ. السعر: '.fox_usd($total)]; }
    catch(Throwable $e) { fox_release_purchase($db,$uid,$p); return ['ok'=>false,'message'=>'تعذر إنشاء خصم وسجل آمنين؛ لم يُرسل طلب شراء للمزود.']; }
    if($kind==='tg'){$path='/v1/servers/'.rawurlencode($server).'/buy';$body=['country'=>$code,'client_ref'=>$ref];}
    elseif($kind==='wa'){$path='/v1/whatsapp/buy';$body=['country_id'=>$code,'accept_terms'=>1,'client_ref'=>$ref];}
    elseif($kind==='session'){$path='/v1/sessions/buy';$body=['country'=>$code,'quantity'=>$qty,'client_ref'=>$ref];}
    else return ['ok'=>false,'message'=>'نوع الخدمة غير مدعوم.'];
    $r=fox_api('POST',$path,$body);
    if(!$r['ok']){
        if(!empty($r['ambiguous'])){fox_db($db,"UPDATE fox_orders SET status='review',provider_payload=? WHERE client_ref=?",'ss',[json_encode($r,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();fox_admin_notify('⚠️ <b>طلب FOX يحتاج مراجعة</b>\nالمستخدم: '.$uid.'\nالمرجع: <code>'.$ref.'</code>\nالمبلغ المحجوز: '.fox_usd($total));return ['ok'=>false,'message'=>'نتيجة الشراء غير مؤكدة؛ عُلّق الطلب للمراجعة ولن يعاد إرساله. المرجع: '.$ref];}
        fox_refund($db,$uid,$total,$ref);fox_db($db,"UPDATE fox_orders SET status='refunded',provider_payload=? WHERE client_ref=?",'ss',[json_encode($r,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();
        return ['ok'=>false,'message'=>'رفض المزود الطلب وأُعيد رصيدك. السبب: '.$r['error']];
    }
    $d=$r['data'];$nested=is_array($d['data']??null)?$d['data']:(is_array($d['order']??null)?$d['order']:[]);if(is_array($nested['order']??null))$nested=$nested['order'];
    $oid=(string)fox_val($d,['order_id','id','activation_id','request_id'],fox_val($nested,['order_id','id','activation_id','request_id'],''));
    $phone=(string)fox_val($d,['phone_number','phone','number','msisdn'],fox_val($nested,['phone_number','phone','number','msisdn'],''));
    $status=strtolower((string)fox_val($d,['status','state','order_status'],fox_val($nested,['status','state'],'pending')));
    if($oid===''){fox_db($db,"UPDATE fox_orders SET status='review',provider_payload=? WHERE client_ref=?",'ss',[json_encode($d,JSON_UNESCAPED_UNICODE),$ref]);$db->commit();$db->begin_transaction();fox_admin_notify('⚠️ <b>FOX: استجابة شراء بلا رقم طلب</b>\nالمستخدم: '.$uid.'\nالمرجع: <code>'.$ref.'</code>\nالمبلغ: '.fox_usd($total));return ['ok'=>true,'message'=>'أُرسل الطلب لكن المزود لم يرجع رقم طلب واضحًا. أُحيل للمراجعة. المرجع: '.$ref];}
    fox_db($db,"UPDATE fox_orders SET provider_order_id=?,phone_number=?,status=?,provider_payload=? WHERE client_ref=?",'sssss',[$oid,$phone,$status,json_encode($d,JSON_UNESCAPED_UNICODE),$ref]);
    $db->commit();$db->begin_transaction();
    fox_admin_notify('🦊 <b>طلب FOX جديد</b>\nالمستخدم: '.$uid.'\nالخدمة: '.htmlspecialchars($kind,ENT_QUOTES,'UTF-8').'\nالدولة: '.htmlspecialchars($country,ENT_QUOTES,'UTF-8').'\nرقم الطلب: <code>'.$oid.'</code>\nالمبلغ: '.fox_usd($total));
    return ['ok'=>true,'message'=>'تم إنشاء طلب FOX بنجاح. رقم الطلب: '.$oid.($phone!==''?" · الرقم: ".$phone:'')." · الحالة: ".$status." · السعر: ".fox_usd($total).""];
}
function fox_orders(mysqli $db,int $uid,int $chat,int $message): void {
    $r=fox_db($db,"SELECT id,kind,country_name,price_usd_cents,status FROM fox_orders WHERE user_id=? ORDER BY id DESC LIMIT 15",'i',[$uid]);$buttons=[];$text="📋 <b>طلبات FOX الأخيرة</b>\n";
    if(is_array($r))foreach($r as $o){$buttons[]=[['text'=>mb_substr(strtoupper($o['kind']).' · '.$o['country_name'].' · '.$o['status'],0,60),'callback_data'=>'fox|order|'.$o['id']]];$text.="\n#".$o['id'].' · '.htmlspecialchars($o['country_name'],ENT_QUOTES,'UTF-8').' · '.fox_usd((int)$o['price_usd_cents']).' · '.htmlspecialchars($o['status'],ENT_QUOTES,'UTF-8');}
    if(!$r)$text.="\nلا توجد طلبات بعد.";$buttons[]=fox_back('fox|home');fox_ui($text,$buttons,$chat,$message);
}
function fox_order(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);if(!is_array($r)||empty($r[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}$o=$r[0];$kind=$o['kind'];
    if($o['provider_order_id']!==''){
        $prefix=$kind==='wa'?'/v1/whatsapp/orders/':($kind==='session'?'/v1/sessions/orders/':'/v1/orders/');$fresh=fox_api('GET',$prefix.rawurlencode($o['provider_order_id']));
        if($fresh['ok']){$d=$fresh['data'];$n=is_array($d['data']??null)?$d['data']:(is_array($d['order']??null)?$d['order']:[]);if(is_array($n['order']??null))$n=$n['order'];$st=strtolower((string)fox_val($d,['status','state'],fox_val($n,['status','state'],$o['status'])));$ph=(string)fox_val($d,['phone_number','phone','number','msisdn'],fox_val($n,['phone_number','phone','number','msisdn'],$o['phone_number']));fox_db($db,"UPDATE fox_orders SET status=?,phone_number=?,provider_payload=? WHERE id=?",'sssi',[$st,$ph,json_encode($d,JSON_UNESCAPED_UNICODE),$id]);$db->commit();$db->begin_transaction();$o['status']=$st;$o['phone_number']=$ph;}
    }
    $text="🧾 <b>طلب FOX #".$id."</b>\nالدولة: ".htmlspecialchars($o['country_name'],ENT_QUOTES,'UTF-8')."\nالحالة: ".htmlspecialchars($o['status'],ENT_QUOTES,'UTF-8')."\n";
    if($o['phone_number']!=='')$text.="الرقم: <code>".htmlspecialchars($o['phone_number'],ENT_QUOTES,'UTF-8')."</code>\n";$text.='المبلغ: '.fox_usd((int)$o['price_usd_cents']);
    $b=[];if($o['provider_order_id']===''&&in_array($o['status'],['review','submitting'],true))$b[]=[['text'=>'🔎 مطابقة مرجع الطلب مع FOX','callback_data'=>'fox|reconcile|'.$id]];if($kind==='tg'||$kind==='wa')$b[]=[['text'=>'🔐 جلب كود التفعيل','callback_data'=>'fox|code|'.$id]];if($kind==='session'&&strtolower($o['status'])==='ready')$b[]=[['text'=>'📦 تنزيل ZIP','callback_data'=>'fox|download|'.$id]];$b[]=[['text'=>'🔄 تحديث الحالة','callback_data'=>'fox|order|'.$id]];$b[]=fox_back('fox|orders');fox_ui($text,$b,$chat,$message);
}


function fox_reconcile_order(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $rows=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);
    if(!is_array($rows)||empty($rows[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}
    $o=$rows[0];if($o['provider_order_id']!==''){fox_order($db,$uid,$chat,$message,$id);return;}
    $path=$o['kind']==='wa'?'/v1/whatsapp/orders':($o['kind']==='session'?'/v1/sessions/orders':'/v1/orders');
    $r=fox_api('GET',$path);
    if(!$r['ok']){fox_ui('تعذر التحقق من الطلب لدى FOX: '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $match=null;
    foreach(fox_list($r['data']) as $candidate){
        if(!is_array($candidate))continue;
        $nested=is_array($candidate['data']??null)?$candidate['data']:(is_array($candidate['order']??null)?$candidate['order']:$candidate);
        if(is_array($nested['order']??null))$nested=$nested['order'];
        $ref=(string)fox_val($candidate,['client_ref','client_reference','reference'],fox_val($nested,['client_ref','client_reference','reference'],''));
        if($ref!==''&&hash_equals((string)$o['client_ref'],$ref)){$match=$nested;break;}
    }
    if($match===null){fox_ui('لم يظهر المرجع في آخر 50 طلبًا لدى FOX حتى الآن. بقي الطلب معلّقًا للمراجعة؛ لم نعد الإرسال ولم نُرجع الرصيد لأن النتيجة غير محسومة.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $oid=(string)fox_val($match,['order_id','id','activation_id','request_id'],'');
    $phone=(string)fox_val($match,['phone_number','phone','number','msisdn'],'');
    $status=strtolower((string)fox_val($match,['status','state','order_status'],'review'));
    fox_db($db,"UPDATE fox_orders SET provider_order_id=?,phone_number=?,status=?,provider_payload=? WHERE id=?",'ssssi',[$oid,$phone,$status,json_encode($match,JSON_UNESCAPED_UNICODE),$id]);
    $db->commit();$db->begin_transaction();
    fox_order($db,$uid,$chat,$message,$id);
}

function fox_code_rate_allowed(mysqli $db): bool {
    $db->begin_transaction();
    try {
        $r=fox_db($db,"SELECT payload FROM fox_user_state WHERE user_id=0 FOR UPDATE");
        $p=(is_array($r)&&!empty($r[0]))?json_decode((string)$r[0]['payload'],true):[];
        $last=(int)($p['global_code_last_at']??0);
        if($last>0 && time()-$last<3){$db->rollback();$db->begin_transaction();return false;}
        $json=json_encode(['global_code_last_at'=>time()]);
        if(is_array($r)&&!empty($r[0])) {$saved=fox_db($db,"UPDATE fox_user_state SET state='rate_limit',payload=? WHERE user_id=0",'s',[$json]);}
        else {$saved=fox_db($db,"INSERT INTO fox_user_state(user_id,state,payload) VALUES(0,'rate_limit',?)",'s',[$json]);}
        if($saved===false){$db->rollback();$db->begin_transaction();return false;}
        $db->commit();$db->begin_transaction();return true;
    } catch(Throwable $e){$db->rollback();$db->begin_transaction();return false;}
}

function fox_code(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT * FROM fox_orders WHERE id=? AND user_id=? LIMIT 1",'ii',[$id,$uid]);if(!is_array($r)||empty($r[0])){fox_ui('الطلب غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}$o=$r[0];
    if($o['provider_order_id']===''){fox_ui('الطلب قيد المراجعة ولا يملك رقم مزود بعد.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    if($o['last_code_check']&&time()-strtotime($o['last_code_check'])<3){fox_ui('انتظر 3 ثوانٍ على الأقل قبل طلب الكود مجددًا.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    if(!fox_code_rate_allowed($db)){fox_ui('انتظر 3 ثوانٍ على الأقل بين طلبات الأكواد.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    fox_db($db,"UPDATE fox_orders SET last_code_check=NOW() WHERE id=?",'i',[$id]);$db->commit();$db->begin_transaction();
    $prefix=$o['kind']==='wa'?'/v1/whatsapp/orders/':'/v1/orders/';$r=fox_api('GET',$prefix.rawurlencode($o['provider_order_id']).'/code');
    if(!$r['ok']){fox_ui('تعذر جلب الكود: '.htmlspecialchars($r['error'],ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $d=$r['data'];$n=is_array($d['data']??null)?$d['data']:(is_array($d['sms']??null)?$d['sms']:[]);if(is_array($n['sms']??null))$n=$n['sms'];$code=(string)fox_val($d,['code','activation_code','otp','sms_code'],fox_val($n,['code','activation_code','otp','sms_code'],''));
    fox_ui($code!==''?"🔐 <b>كود التفعيل:</b>\n<code>".htmlspecialchars($code,ENT_QUOTES,'UTF-8').'</code>':'لم يصل الكود بعد. حاول لاحقًا.',[fox_back('fox|order|'.$id)],$chat,$message);
}
function fox_download(mysqli $db,int $uid,int $chat,int $message,int $id): void {
    $r=fox_db($db,"SELECT provider_order_id,status FROM fox_orders WHERE id=? AND user_id=? AND kind='session' LIMIT 1",'ii',[$id,$uid]);
    if(!is_array($r)||empty($r[0])||$r[0]['provider_order_id']===''){fox_ui('طلب الجلسة غير موجود.',[fox_back('fox|orders')],$chat,$message);return;}
    if(strtolower($r[0]['status'])!=='ready'){fox_ui('ملف ZIP لم يصبح جاهزًا بعد. حدّث الحالة لاحقًا.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $url=rtrim(FOX_BASE_URL,'/').'/v1/sessions/orders/'.rawurlencode($r[0]['provider_order_id']).'/download';$ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-API-Key: '.trim((string)FOX_API_KEY),'Accept: application/zip, application/octet-stream'],CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>60,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $bytes=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if($bytes===false||$status<200||$status>=300||substr((string)$bytes,0,2)!=='PK'){fox_ui('تعذر تنزيل ZIP الآن: '.htmlspecialchars($err?:('HTTP '.$status),ENT_QUOTES,'UTF-8'),[fox_back('fox|order|'.$id)],$chat,$message);return;}
    $tmp=tempnam(sys_get_temp_dir(),'fox_session_');if($tmp===false||file_put_contents($tmp,$bytes)===false){if($tmp)@unlink($tmp);fox_ui('تعذر تجهيز الملف للتسليم.',[fox_back('fox|order|'.$id)],$chat,$message);return;}
    bot('sendDocument',['chat_id'=>$chat,'document'=>new CURLFile($tmp,'application/zip','telegram-sessions-'.$id.'.zip'),'caption'=>'📦 حزمة جلسات Telegram جاهزة.']);@unlink($tmp);
}
function fox_handle(mysqli $db,$rshq,int $chat,int $message,int $uid,?string $data,?string $text,?string $callbackId=null): bool {
    if($data!==null&&str_starts_with($data,'fox|')){
        if($callbackId)bot('answerCallbackQuery',['callback_query_id'=>$callbackId]);$p=explode('|',$data);$a=$p[1]??'';
        if($a==='home'){fox_home($chat,$message);return true;}
        if($a==='servers'){fox_servers($db,$uid,$chat,$message);return true;}
        if($a==='server'){$s=fox_state_get($db,$uid);$list=$s['payload']['servers']??[];$i=(int)($p[2]??-1);if(!isset($list[$i])){fox_ui('انتهت صلاحية قائمة السيرفرات.',[fox_back('fox|servers')],$chat,$message);return true;}$v=$list[$i];if(!is_array($v))$v=['id'=>(string)$v];$server=(string)fox_val($v,['server','server_id','id','code','name'],'');fox_countries($db,$uid,$chat,$message,'tg',0,$server);return true;}
        if($a==='countries'){$s=fox_state_get($db,$uid);$server=(string)($s['payload']['server']??'');fox_countries($db,$uid,$chat,$message,(string)($p[2]??'tg'),(int)($p[3]??0),$server);return true;}
        if($a==='country'){fox_country($db,$uid,$chat,$message,(int)($p[2]??-1));return true;}
        if($a==='search'){$s=fox_state_get($db,$uid);fox_state_set($db,$uid,'search',$s['payload']);fox_ui('أرسل اسم الدولة أو جزءًا منه للبحث:',[fox_back('fox|home')],$chat,$message);return true;}
        if($a==='qty'){$s=fox_state_get($db,$uid);$s['payload']['quantity']=max(1,min(20,(int)($p[2]??1)));fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تحديد الكمية: '.$s['payload']['quantity'],[[['text'=>'متابعة','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message);return true;}
        if($a==='qtycustom'){$s=fox_state_get($db,$uid);fox_state_set($db,$uid,'qty_custom',$s['payload']);fox_ui('أرسل كمية من 1 إلى 20:',[fox_back('fox|home')],$chat,$message);return true;}
        if($a==='waaccept'){$s=fox_state_get($db,$uid);$s['payload']['wa_terms_accepted']=true;fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تسجيل موافقتك. تابع إلى المعاينة.',[[['text'=>'معاينة وتأكيد الشراء','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message);return true;}
        if($a==='preview'){$s=fox_state_get($db,$uid);$v=$s['payload'];$kind=(string)($v['kind']??'');if(!isset($v['selected'])||(int)($v['price_cents']??0)<=0||fox_country_id($v['selected'])===''){fox_ui('الدولة أو السعر غير صالحين؛ أعد فتح القائمة.',[fox_back('fox|home')],$chat,$message);return true;}if($kind==='wa' && empty($v['wa_terms_accepted'])){fox_ui('يجب الموافقة على تحذير WhatsApp أولًا.',[[['text'=>'أوافق على الشروط','callback_data'=>'fox|waaccept']],fox_back('fox|home')],$chat,$message);return true;}$q=$kind==='session'?max(1,min(20,(int)($v['quantity']??1))):1;$total=(int)$v['price_cents']*$q;$amount=$total;$bal=wallet_balance($db,$uid);$body="🧾 <b>مراجعة طلب FOX</b>\nالخدمة: ".htmlspecialchars($kind,ENT_QUOTES,'UTF-8')."\nالدولة: ".htmlspecialchars(fox_country_display_name($v['selected']),ENT_QUOTES,'UTF-8')."\nالكمية: {$q}\nتكلفة المزود: ".fox_usd($total)."\nالسعر: ".fox_usd($amount)."\nرصيدك: ".fox_usd($bal)."";fox_ui($body,[[['text'=>'✅ تأكيد الشراء','callback_data'=>'fox|confirm']],[['text'=>'إلغاء','callback_data'=>'fox|home']]],$chat,$message);return true;}
        if($a==='confirm'&&(string)FOX_LIVE_ORDERS!=='1'){fox_ui('الشراء المباشر متوقف حاليًا. لم يتم خصم أي رصيد. فعّل FOX_LIVE_ORDERS=1 في Railway بعد ضبط المفتاح والتحقق من الأسعار.',[[['text'=>'العودة للقسم','callback_data'=>'fox|home']]],$chat,$message);return true;}
        if($a==='confirm'){$claimed=fox_claim_purchase($db,$uid);if($claimed===null){fox_ui('تم استلام تأكيد هذا الطلب مسبقًا أو انتهت صلاحيته. افتح قسم طلباتي للتحقق، ولن نرسل عملية شراء ثانية.',[[['text'=>'📋 طلباتي','callback_data'=>'fox|orders']],fox_back('fox|home')],$chat,$message);return true;}$res=fox_purchase($db,$uid,$claimed);$buttons=[];if(!empty($res['refresh']))$buttons[]=[['text'=>'🔄 إعادة معاينة السعر','callback_data'=>'fox|preview']];$buttons[]=[['text'=>'📋 طلباتي','callback_data'=>'fox|orders']];$buttons[]=fox_back('fox|home');fox_ui(($res['ok']?'✅ ':'❌ ').htmlspecialchars($res['message'],ENT_QUOTES,'UTF-8'),$buttons,$chat,$message);return true;}
        if($a==='orders'){fox_orders($db,$uid,$chat,$message);return true;}
        if($a==='order'){fox_order($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='reconcile'){fox_reconcile_order($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='code'){fox_code($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        if($a==='download'){fox_download($db,$uid,$chat,$message,(int)($p[2]??0));return true;}
        return true;
    }
    if($text!==null&&$uid>0){$s=fox_state_get($db,$uid);if($s['state']==='search'){$needle=mb_strtolower(trim($text));$hits=[];foreach(($s['payload']['countries']??[]) as $i=>$c){if(!is_array($c))$c=['name'=>(string)$c];if(mb_strpos(mb_strtolower(fox_country_display_name($c)),$needle)!==false)$hits[]=[['text'=>mb_substr(fox_country_display_name($c),0,50),'callback_data'=>'fox|country|'.$i]];}$hits=array_slice($hits,0,40);$hits[]=fox_back('fox|home');fox_state_set($db,$uid,'countries',$s['payload']);fox_ui($hits?'نتائج البحث عن: '.htmlspecialchars($text,ENT_QUOTES,'UTF-8'):'لم أجد دولة بهذا الاسم.',$hits,$chat,$message,false);return true;}
        if($s['state']==='qty_custom'){if(!preg_match('/^\d{1,2}$/',trim($text))||(int)$text<1||(int)$text>20){fox_ui('الكمية يجب أن تكون من 1 إلى 20.',[fox_back('fox|home')],$chat,$message,false);return true;}$s['payload']['quantity']=(int)$text;fox_state_set($db,$uid,'selected',$s['payload']);fox_ui('تم تحديد الكمية: '.(int)$text,[[['text'=>'متابعة','callback_data'=>'fox|preview']],fox_back('fox|home')],$chat,$message,false);return true;}}
    return false;
}
