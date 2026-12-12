<?php
// Country dialling codes for phone number fields: ISO code => [name, dial code].
// Ghana is listed first because it is the default.

const PHONE_COUNTRIES = [
    'GH' => ['Ghana', '233'],
    'NG' => ['Nigeria', '234'],
    'CI' => ["Côte d'Ivoire", '225'],
    'TG' => ['Togo', '228'],
    'BF' => ['Burkina Faso', '226'],
    'BJ' => ['Benin', '229'],
    'SN' => ['Senegal', '221'],
    'LR' => ['Liberia', '231'],
    'SL' => ['Sierra Leone', '232'],
    'GM' => ['Gambia', '220'],
    'GN' => ['Guinea', '224'],
    'ML' => ['Mali', '223'],
    'NE' => ['Niger', '227'],
    'CM' => ['Cameroon', '237'],
    'KE' => ['Kenya', '254'],
    'UG' => ['Uganda', '256'],
    'TZ' => ['Tanzania', '255'],
    'RW' => ['Rwanda', '250'],
    'ET' => ['Ethiopia', '251'],
    'ZA' => ['South Africa', '27'],
    'ZM' => ['Zambia', '260'],
    'ZW' => ['Zimbabwe', '263'],
    'BW' => ['Botswana', '267'],
    'NA' => ['Namibia', '264'],
    'MZ' => ['Mozambique', '258'],
    'AO' => ['Angola', '244'],
    'CD' => ['DR Congo', '243'],
    'CG' => ['Congo', '242'],
    'GA' => ['Gabon', '241'],
    'EG' => ['Egypt', '20'],
    'MA' => ['Morocco', '212'],
    'DZ' => ['Algeria', '213'],
    'TN' => ['Tunisia', '216'],
    'LY' => ['Libya', '218'],
    'SD' => ['Sudan', '249'],
    'GB' => ['United Kingdom', '44'],
    'IE' => ['Ireland', '353'],
    'US' => ['United States', '1'],
    'CA' => ['Canada', '1'],
    'DE' => ['Germany', '49'],
    'FR' => ['France', '33'],
    'NL' => ['Netherlands', '31'],
    'BE' => ['Belgium', '32'],
    'IT' => ['Italy', '39'],
    'ES' => ['Spain', '34'],
    'PT' => ['Portugal', '351'],
    'CH' => ['Switzerland', '41'],
    'AT' => ['Austria', '43'],
    'SE' => ['Sweden', '46'],
    'NO' => ['Norway', '47'],
    'DK' => ['Denmark', '45'],
    'FI' => ['Finland', '358'],
    'PL' => ['Poland', '48'],
    'RU' => ['Russia', '7'],
    'TR' => ['Turkey', '90'],
    'AE' => ['United Arab Emirates', '971'],
    'SA' => ['Saudi Arabia', '966'],
    'QA' => ['Qatar', '974'],
    'KW' => ['Kuwait', '965'],
    'LB' => ['Lebanon', '961'],
    'IL' => ['Israel', '972'],
    'IN' => ['India', '91'],
    'PK' => ['Pakistan', '92'],
    'BD' => ['Bangladesh', '880'],
    'CN' => ['China', '86'],
    'HK' => ['Hong Kong', '852'],
    'JP' => ['Japan', '81'],
    'KR' => ['South Korea', '82'],
    'SG' => ['Singapore', '65'],
    'MY' => ['Malaysia', '60'],
    'PH' => ['Philippines', '63'],
    'ID' => ['Indonesia', '62'],
    'AU' => ['Australia', '61'],
    'NZ' => ['New Zealand', '64'],
    'BR' => ['Brazil', '55'],
    'MX' => ['Mexico', '52'],
    'AR' => ['Argentina', '54'],
    'JM' => ['Jamaica', '1'],
    'TT' => ['Trinidad and Tobago', '1'],
];

// Flag emoji from a 2-letter ISO code (e.g. "GH" => 🇬🇭).
function country_flag(string $iso): string {
    $iso = strtoupper($iso);
    return mb_chr(0x1F1E6 + ord($iso[0]) - 65) . mb_chr(0x1F1E6 + ord($iso[1]) - 65);
}

// Builds an international number like "+233201234567" from a country and what the
// user typed. Returns [number, error]; number is '' when the field was left empty.
function phone_international(string $iso, string $typed): array {
    $digits = preg_replace('/\D+/', '', $typed);
    if ($digits === '') return ['', null];

    if (!isset(PHONE_COUNTRIES[$iso])) return ['', 'Choose a country code for your phone number.'];
    $code = PHONE_COUNTRIES[$iso][1];

    // Accept numbers typed with the country code or a leading 0 (e.g. 0201234567)
    if (strpos(trim($typed), '+') === 0 && strpos($digits, $code) === 0) {
        $digits = substr($digits, strlen($code));
    }
    $digits = ltrim($digits, '0');

    if (strlen($digits) < 6 || strlen($digits) > 14) {
        return ['', 'Enter a valid phone number.'];
    }
    return ['+' . $code . $digits, null];
}
