<?php

namespace XeTube;

/**
 * Countries and the regions they're in, for sifting big live playlists (iptv-org's thousands): a stream's country comes
 * from its playlist (tvg-country, or the code in its tvg-id, "BBCNews.uk@HD"). Names in English; unknown codes are kept
 * as they are, in "Elsewhere".
 */
final class Regions
{
    public const NAMES = [
        'na' => 'North America', 'ca' => 'Central America & Caribbean', 'sa' => 'South America', 'eu' => 'Europe',
        'me' => 'Middle East & North Africa', 'af' => 'Africa', 'as' => 'Asia', 'oc' => 'Oceania', 'xx' => 'Elsewhere',
    ];

    /** code => [name, region]. */
    private const LIST = <<<TXT
        us United States na|ca Canada na|mx Mexico na|gl Greenland na|bm Bermuda na|pm Saint Pierre and Miquelon na
        gt Guatemala ca|bz Belize ca|sv El Salvador ca|hn Honduras ca|ni Nicaragua ca|cr Costa Rica ca|pa Panama ca|cu Cuba ca
        do Dominican Republic ca|ht Haiti ca|jm Jamaica ca|pr Puerto Rico ca|tt Trinidad and Tobago ca|bs Bahamas ca|bb Barbados ca
        aw Aruba ca|cw Curaçao ca|sx Sint Maarten ca|bq Caribbean Netherlands ca|mq Martinique ca|gp Guadeloupe ca|kn Saint Kitts and Nevis ca
        lc Saint Lucia ca|vc Saint Vincent and the Grenadines ca|ag Antigua and Barbuda ca|dm Dominica ca|gd Grenada ca|vg British Virgin Islands ca
        vi U.S. Virgin Islands ca|ky Cayman Islands ca|tc Turks and Caicos ca|ai Anguilla ca|ms Montserrat ca|bl Saint Barthélemy ca|mf Saint Martin ca
        br Brazil sa|ar Argentina sa|cl Chile sa|pe Peru sa|co Colombia sa|ve Venezuela sa|ec Ecuador sa|bo Bolivia sa|py Paraguay sa
        uy Uruguay sa|gy Guyana sa|sr Suriname sa|gf French Guiana sa|fk Falkland Islands sa
        uk United Kingdom eu|gb United Kingdom eu|ie Ireland eu|fr France eu|de Germany eu|it Italy eu|es Spain eu|pt Portugal eu|nl Netherlands eu
        be Belgium eu|lu Luxembourg eu|ch Switzerland eu|at Austria eu|se Sweden eu|no Norway eu|dk Denmark eu|fi Finland eu|is Iceland eu
        pl Poland eu|cz Czechia eu|sk Slovakia eu|hu Hungary eu|ro Romania eu|bg Bulgaria eu|gr Greece eu|cy Cyprus eu|mt Malta eu
        si Slovenia eu|hr Croatia eu|ba Bosnia and Herzegovina eu|rs Serbia eu|me Montenegro eu|mk North Macedonia eu|al Albania eu
        xk Kosovo eu|ee Estonia eu|lv Latvia eu|lt Lithuania eu|by Belarus eu|ua Ukraine eu|md Moldova eu|ru Russia eu|ad Andorra eu
        mc Monaco eu|sm San Marino eu|va Vatican City eu|li Liechtenstein eu|fo Faroe Islands eu|gi Gibraltar eu|im Isle of Man eu
        je Jersey eu|gg Guernsey eu|ge Georgia eu|am Armenia eu|az Azerbaijan eu|tr Turkey eu
        ae United Arab Emirates me|sa Saudi Arabia me|qa Qatar me|kw Kuwait me|bh Bahrain me|om Oman me|ye Yemen me|iq Iraq me
        ir Iran me|sy Syria me|lb Lebanon me|jo Jordan me|il Israel me|ps Palestine me|eg Egypt me|ly Libya me|tn Tunisia me
        dz Algeria me|ma Morocco me|eh Western Sahara me|sd Sudan me
        ng Nigeria af|gh Ghana af|ke Kenya af|ug Uganda af|tz Tanzania af|rw Rwanda af|bi Burundi af|et Ethiopia af|er Eritrea af
        so Somalia af|dj Djibouti af|za South Africa af|na Namibia af|bw Botswana af|zw Zimbabwe af|zm Zambia af|mw Malawi af
        mz Mozambique af|ao Angola af|cd DR Congo af|cg Congo af|ga Gabon af|cm Cameroon af|gq Equatorial Guinea af|td Chad af
        cf Central African Republic af|ne Niger af|ml Mali af|bf Burkina Faso af|sn Senegal af|gm Gambia af|gn Guinea af
        gw Guinea-Bissau af|sl Sierra Leone af|lr Liberia af|ci Côte d'Ivoire af|tg Togo af|bj Benin af|mr Mauritania af
        cv Cape Verde af|st São Tomé and Príncipe af|mg Madagascar af|mu Mauritius af|sc Seychelles af|km Comoros af|re Réunion af
        yt Mayotte af|ls Lesotho af|sz Eswatini af|ss South Sudan af
        cn China as|hk Hong Kong as|mo Macao as|tw Taiwan as|jp Japan as|kr South Korea as|kp North Korea as|mn Mongolia as
        in India as|pk Pakistan as|bd Bangladesh as|lk Sri Lanka as|np Nepal as|bt Bhutan as|mv Maldives as|af Afghanistan as
        kz Kazakhstan as|uz Uzbekistan as|tm Turkmenistan as|kg Kyrgyzstan as|tj Tajikistan as|th Thailand as|vn Vietnam as
        la Laos as|kh Cambodia as|mm Myanmar as|my Malaysia as|sg Singapore as|id Indonesia as|ph Philippines as|bn Brunei as|tl Timor-Leste as
        au Australia oc|nz New Zealand oc|pg Papua New Guinea oc|fj Fiji oc|ws Samoa oc|to Tonga oc|vu Vanuatu oc|sb Solomon Islands oc
        nc New Caledonia oc|pf French Polynesia oc|gu Guam oc|mp Northern Mariana Islands oc|as American Samoa oc|ki Kiribati oc
        fm Micronesia oc|mh Marshall Islands oc|pw Palau oc|nr Nauru oc|tv Tuvalu oc|ck Cook Islands oc
        TXT;

    private static ?array $map = null;

    /** A playlist's country code as ours (iptv-org writes "uk"), or '' when it isn't a two-letter code. */
    public static function Code(string $code): string
    {
        $code = strtolower(trim($code));
        if (!preg_match('~^[a-z]{2}$~', $code))
            return '';
        return $code === 'uk' ? 'gb' : $code;
    }

    public static function Name(string $code): string
    {
        return self::Map()[$code][0] ?? strtoupper($code);
    }

    public static function Region(string $code): string
    {
        return self::Map()[$code][1] ?? 'xx';
    }

    /** Every country code in a region (both "uk" and "gb" for Europe). */
    public static function Codes(string $region): array
    {
        return array_keys(array_filter(self::Map(), fn($v) => $v[1] === $region));
    }

    /** The country's flag (regional indicator letters), '' for no code. */
    public static function Flag(string $code): string
    {
        if (!preg_match('~^[a-z]{2}$~', $code))
            return '';
        return mb_chr(0x1F1E6 + ord($code[0]) - 97) . mb_chr(0x1F1E6 + ord($code[1]) - 97);
    }

    /** Every country's name, lower-cased (whole names: "united states"). */
    public static function Countries(): array
    {
        return array_values(array_unique(array_map(fn($x) => mb_strtolower($x[0]), self::Map())));
    }

    private static function Map(): array
    {
        if (self::$map === null)
        {
            self::$map = [];
            foreach (preg_split('~[|\n]~', self::LIST) as $entry)
                if (preg_match('~^\s*([a-z]{2}) (.+) ([a-z]{2})\s*$~u', $entry, $m))
                    self::$map[$m[1]] ??= [$m[2], $m[3]];
        }
        return self::$map;
    }
}
