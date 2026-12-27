<?php

namespace App\Services\Suppliers;

use Illuminate\Support\Str;

/**
 * Validasi SN dari pemasok sebelum diteruskan ke member, API, webhook dan CSV.
 *
 * SN asli Digiflazz dapat memuat spasi dan tanda baca, misalnya token PLN
 * "1234-5678-9012-3456-7890/NAMA/R1/1300VA/12.5". SN yang ditahan tidak diperbaiki
 * diam-diam: pemanggil menyimpan null, menandai pesanan untuk ditinjau dan mengaudit
 * alasannya. Bukti asli pemasok tetap utuh dan hanya nilai aslinya yang dapat dilepas dua admin.
 *
 * Dua representasi:
 * - Nilai asli: satu-satunya nilai yang pernah dikembalikan, byte demi byte, tanpa trim
 *   atau normalisasi.
 * - Salinan periksa (privat, tidak pernah dikembalikan): bentuk lebar penuh dilipat ke ASCII,
 *   tanda gabungan dibuang dan huruf Latin beraksen dilipat ke huruf dasarnya, supaya deteksi
 *   tidak terkecoh "０８１２…", "sëller" atau "dİgiflazz".
 *
 * Alasan penahanan, menurut urutan pemeriksaan:
 * - missing: SN kosong atau bukan string.
 * - invalid: bukan UTF-8, lebih dari 255 karakter, karakter kontrol/format/bidi (\p{C}),
 *   pemisah baris, spasi non-ASCII, ASCII di luar daftar (< > ` \ { } @), atau tanpa huruf/angka.
 * - contact: kontak atau tautan seller. Kata kunci kuat, URL, nama domain, nomor dengan kode
 *   negara "+", atau kata kunci lemah ("CS", "WA") bersama nomor telepon.
 * - phone_like: berbentuk nomor ponsel Indonesia tanpa kata kunci. Tidak dapat dipastikan
 *   apakah kontak atau SN produk.
 * - unicode: karakter yang dapat menyamar atau mengubah urutan tampilan: Kirill, Yunani, RTL,
 *   campuran huruf Latin dan aksara lain dalam satu kata, digit non-ASCII, tanda gabungan
 *   berlebih, simbol. Aksara lain yang tidak menyerupai Latin (Thai, Jawa, CJK, …) diterima,
 *   kecuali pada produk domestik (pulsa, data, PPOB) yang SN-nya selalu Latin.
 *
 * contact, phone_like dan unicode dapat dilepas dua admin. missing dan invalid tidak pernah.
 *
 * Batas: tanpa ekstensi intl tidak ada tabel confusable lengkap. Nomor yang ditulis dengan kata
 * ("nol delapan…") atau kalimat kontak dalam aksara non-Latin tanpa nomor tidak terdeteksi.
 */
final class SerialNumber
{
    // Sama dengan panjang kolom transactions.sn (VARCHAR 255, dihitung per karakter).
    public const MAX_LENGTH = 255;

    public const RELEASABLE = ['contact', 'phone_like', 'unicode'];

    // categories.type yang SN-nya diterbitkan operator atau biller dalam negeri.
    private const DOMESTIC = ['pulsa', 'data', 'ppob'];

    // Karakter kontrol, format, bidi, privat, belum ditetapkan, serta spasi/pemisah non-ASCII.
    private const FORBIDDEN_UNICODE = '~\p{C}|(?! )\p{Z}~u';

    private const FORBIDDEN_ASCII = '~[^\x{80}-\x{10FFFF}A-Za-z0-9 .,:;/_#()\[\]+&\'"*=!?%|\~^$-]~u';

    private const LATIN = 'A-Za-z\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{24F}';

    // ASCII yang diizinkan dan huruf Latin dengan paling banyak satu tanda gabungan.
    private const LATIN_TEXT = '(?:['.self::LATIN.'][\x{300}-\x{36F}]?|[0-9 .,:;/_#()\[\]+&\'"*=!?%|\~^$-])';

    // Aksara yang bentuk hurufnya tidak menyerupai Latin dan ditulis dari kiri ke kanan.
    private const SCRIPT = '\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Javanese}\p{Balinese}\p{Sundanese}\p{Devanagari}\p{Tamil}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';

    // Kata kunci kuat: cukup muncul di mana saja. "Bestseller" adalah nama produk, bukan kontak.
    private const STRONG = '~digiflazz|omnisaku|vip[\s._-]*payment|whatsapp|telegram|(?<!best)seller|hubungi|kontak~i';

    // Setelah pemisah dibuang dan angka pengganti huruf dilipat: "tele-gram", "wh4tsapp".
    private const DISGUISED = '~digiflazz|omnisaku|vippayment|whatsapp|telegram|hubungi|(?<!best)seller|kontak~i';

    private const URL = '~https?:|www\.|(?<!:)//~i';

    // Domain pemendek atau kontak. Batas kanan menjaga nama "A.WA.MELATI" dan "S.T.MEGASARI".
    private const SHORTENER = '~(?<![a-z0-9])(?:wa\.me|t\.me|bit\.ly|s\.id|linktr\.ee|tinyurl\.com'
        .'|lynk\.id|shorturl\.at|cutt\.ly)(?![a-z0-9])~i';

    // Kata kontak terpisah atau diikuti ID. Jangan potong kata Han lain di tengah.
    private const CJK_CONTACT = '~联系客服|(?:客服|微信|联系)(?=[ :#._/-]*[a-z0-9])|(?<!\p{L})(?:客服|微信|联系)(?!\p{L})~iu';

    // Struktur host dengan path, port atau query juga berlaku untuk TLD baru dan IDN. Port cukup
    // untuk menandai host, tanpa garis miring sesudahnya. TLD wajib huruf, jadi jam bukan host.
    private const HOST_PATH = '~(?<![\p{L}\p{N}.-])(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?\.)+'
        .'(?:\p{L}{2,63}|xn--[a-z0-9-]{2,59})(?::\d{1,5}(?![\p{L}\p{N}])|(?=[/?#]))~iu';

    private const GENERIC_TLD = '(?:top|cfd|icu|live|fun|dev|vip|pro|click|ai|com|net|org|shop|store|xyz|link|site|online|info|biz|app|page|club|web\.id|co\.id|my\.id)';

    // Domain umum. TLD dua huruf memerlukan label tiga huruf agar inisial nama tidak tertahan.
    // Domain bertingkat ber-TLD umum ("a.b.com") boleh berlabel satu huruf. Diperiksa pada salinan
    // utuh, sebelum withoutCustomerInitials() menyamarkan segmen nama.
    private const DOMAIN = '~(?<![a-z0-9])(?:(?:[a-z0-9-]+\.){2,}'.self::GENERIC_TLD
        .'|[a-z0-9-]{2,}\.'.self::GENERIC_TLD
        .'|[a-z0-9-]{3,}\.(?:id|co|me|io|ly|to|cc|gg|tv|my|sg|ee|at|us))(?![a-z0-9])~i';

    // Kata kunci lemah sebagai token utuh. Sendirian tidak menahan, tetapi bersama nomor telepon
    // berarti kontak.
    private const WEAK = '~(?<![a-z0-9.])(?:wa|cs|admin|cp|telp|tlp|telepon|phone|hp|sms|call|chat|line|ig|dm)(?![a-z0-9.])~i';

    // "ADMIN:2500" pada SN pascabayar adalah biaya. Nominal wajib berhenti atau diikuti label lain.
    private const FEE = '~(?<![a-z0-9.])admin\s*[:=]\s*(?:rp\.?\s*)?(?:0|[1-9]\d{0,2}(?:\.\d{3}|\d{0,3}))(?=\s*(?:\z|[/;,|]\s*(?:\z|[a-z])))~i';

    // Deret digit dengan pemisah apa pun selain huruf, 1 sampai 3 karakter.
    private const DIGIT_RUN = '~(?:\+\s{0,3})?\(?\d+(?:[^\p{L}\p{N}]{1,3}\d+)*~u';

    // Pemisah lazim boleh bercampur. Pemisah lain hanya dihitung bila seragam, agar jam dan
    // nominal seperti "08:12:34, 5000" tidak terbaca sebagai nomor.
    private const COMMON_SEPARATOR = '~\A[ .\-/()]+\z~';

    private const MOBILE = '~\A(?:0062|062|62|0)8\d{8,11}\z~';

    private const BARE_MOBILE = '~\A8\d{8,11}\z~';

    // Nomor telepon rumah atau internasional, hanya dinilai bersama kata kunci kontak.
    private const LANDLINE = '~\A(?:0[2-9]\d{7,10}|00[1-9]\d{8,13})\z~';

    public static function safe(mixed $sn, ?string $productType = null): ?string
    {
        return self::inspect($sn, $productType)[0];
    }

    /**
     * @param  ?string  $productType  categories.type produk pesanan, bila diketahui
     * @return array{0: ?string, 1: ?string} SN yang boleh ditampilkan dan alasan penahanan.
     */
    public static function inspect(mixed $sn, ?string $productType = null): array
    {
        if (! is_string($sn) || $sn === '') {
            return [null, 'missing'];
        }
        if (! mb_check_encoding($sn, 'UTF-8') || mb_strlen($sn, 'UTF-8') > self::MAX_LENGTH
            || preg_match(self::FORBIDDEN_UNICODE, $sn)
            || preg_match(self::FORBIDDEN_ASCII, $sn)
            // Minimal satu huruf atau angka. Tanda baca atau spasi saja bukan SN.
            || ! preg_match('~[\p{L}\p{N}]~u', $sn)) {
            return [null, 'invalid'];
        }

        $check = self::checkCopy($sn);
        $disguised = preg_replace('~[^a-z]~i', '', strtr($check, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't']));
        if (preg_match(self::CJK_CONTACT, $check) || preg_match('~\+\s*\d(?:[ .()-]*\d){7,14}(?!\d)~u', $check)
            || preg_match(self::STRONG, $check) || preg_match(self::DISGUISED, $disguised) || preg_match(self::URL, $check)
            || preg_match(self::SHORTENER, $check) || preg_match(self::DOMAIN, $check)
            || preg_match(self::HOST_PATH, self::withoutCustomerInitials($check))) {
            return [null, 'contact'];
        }
        if (preg_match('~\AADMIN-00\d{6}\z~i', $sn) && in_array($productType, ['game', 'voucher'], true)) {
            return [$sn, null];
        }
        if ($reason = self::phoneReason(preg_replace(self::FEE, 'x', $check))) {
            return [null, $reason];
        }

        return self::displayable($sn, $productType) ? [$sn, null] : [null, 'unicode'];
    }

    /**
     * Salinan khusus deteksi. Tidak pernah dikembalikan ke pemanggil.
     */
    private static function checkCopy(string $sn): string
    {
        $check = preg_replace_callback(
            '~[\x{FF01}-\x{FF5E}]~u',
            fn (array $m): string => chr(mb_ord($m[0], 'UTF-8') - 0xFEE0),
            $sn,
        );
        $check = preg_replace('~\p{Mn}+~u', '', str_replace("\u{3000}", ' ', $check));

        $check = str_replace(['。', '｡'], '.', $check);

        return preg_replace_callback('~[\x{C0}-\x{24F}]+~u', fn (array $m): string => Str::ascii($m[0]), $check);
    }

    private static function withoutCustomerInitials(string $check): string
    {
        // S.T.MEGASARI/R1/900VA adalah segmen nama. Domain berisiko tetap diperiksa di atas.
        return preg_replace('~(?<=\d/)(?:[a-z]\.)+(?:[a-z]{2}\.)?[a-z]{2,}(?=/[RBSI]\dM?/\d+VA(?:/|\z))~i', 'NAMA', $check);
    }

    private static function plnToken(string $check): bool
    {
        return (bool) preg_match('~\A(?:Token:\s*)?\d{4}([ -])\d{4}(?:\1\d{4}){3}/'
            // Segmen nama yang diawali label kontak ("CS TOKO", "ADMIN") bukan nama pelanggan.
            .'(?!(?:CS|WA|CP|ADMIN|TELP|TLP|TELEPON|DM)(?![a-z])[^/]*/)[a-z][a-z .\'-]{1,79}/[RBSI]\dM?/\d{2,6}VA(?:/\d+(?:[.,]\d+)?(?:\s*kWh)?)?\z~i', $check);
    }

    private static function phoneReason(string $check): ?string
    {
        // Seluruh SN berupa nomor ponsel tanpa awalan 0, misalnya 81234567890.
        if (preg_match(self::BARE_MOBILE, $check)) {
            return 'phone_like';
        }
        $keyword = (bool) preg_match(self::WEAK, $check);
        preg_match_all(self::DIGIT_RUN, $check, $runs, PREG_OFFSET_CAPTURE);
        foreach ($runs[0] as [$run, $offset]) {
            $before = substr($check, 0, $offset);
            preg_match_all('~\d+~', $run, $g);
            $groups = $g[0];
            $digits = implode('', $groups);
            $length = strlen($digits);
            // Tanda plus di depan nomor berarti kode negara, bukan penjumlahan "100+20".
            if ($run[0] === '+' && ! preg_match('~[a-z0-9]\s*\z~i', $before) && $length >= 8) {
                return 'contact';
            }
            if ($keyword && $length >= 7 && $length <= 15 && preg_match('~(?<![a-z0-9.])(?:wa|cs|admin|cp|telp|tlp|telepon|phone|hp|sms|call|chat|line|ig|dm)[^a-z0-9]{0,5}\z~i', $before)) {
                return 'contact';
            }
            if (preg_match('~\A0[2-7]\d{7,10}\z~', $digits) && count($groups) >= 2) {
                return $keyword ? 'contact' : 'phone_like';
            }
            if (self::tokenShaped($run, $groups) && count($groups) === 5
                && ((! $keyword && ! str_contains($check, '/')) || self::plnToken($check))) {
                continue;
            }
            if (self::containsPhone($run, $groups, $keyword)) {
                return $keyword ? 'contact' : 'phone_like';
            }
        }

        return null;
    }

    /**
     * Nomor yang utuh atau menempel pada kelompok lain, misalnya "1234 0812-3456-7890". Satu
     * kelompok digit tidak pernah dipecah, jadi voucher 16 sampai 20 digit tetap lolos.
     *
     * @param  list<string>  $groups
     */
    private static function containsPhone(string $run, array $groups, bool $keyword): bool
    {
        preg_match_all('~(?<=\d)\D+(?=\d)~', $run, $s);
        $count = count($groups);
        for ($i = 0; $i < $count; $i++) {
            $joined = '';
            $used = [];
            for ($j = $i; $j < $count; $j++) {
                if ($j > $i) {
                    $used[$s[0][$j - 1]] = true;
                }
                $joined .= $groups[$j];
                if (strlen($joined) > 16) {
                    break;
                }
                $phone = preg_match(self::MOBILE, $joined)
                    || ($keyword && (preg_match(self::BARE_MOBILE, $joined) || preg_match(self::LANDLINE, $joined)));
                $uncommon = array_filter(array_keys($used), fn ($separator) => ! preg_match(self::COMMON_SEPARATOR, $separator));
                if ($phone && ($keyword || ! $uncommon || count($used) === 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Pengelompokan token PLN/voucher standar: minimal 4 kelompok, semuanya tepat 4 digit,
     * dengan satu karakter pemisah yang seragam, misalnya "1234-5678-9012-3456-7890".
     *
     * @param  list<string>  $groups
     */
    private static function tokenShaped(string $run, array $groups): bool
    {
        if (count($groups) < 4) {
            return false;
        }
        foreach ($groups as $group) {
            if (strlen($group) !== 4) {
                return false;
            }
        }
        preg_match_all('~(?<=\d)\D+(?=\d)~', $run, $s);
        $separators = array_unique($s[0]);

        return count($separators) === 1 && in_array(reset($separators), ['-', ' '], true);
    }

    private static function displayable(string $sn, ?string $productType): bool
    {
        if (preg_match('~\A'.self::LATIN_TEXT.'+\z~u', $sn)) {
            return true;
        }
        if (in_array($productType, self::DOMESTIC, true)) {
            return false;
        }
        // Setiap huruf aksara diikuti paling banyak tiga tanda vokal atau nada.
        $letter = '(?=['.self::SCRIPT.'])\p{L}\p{M}{0,3}';

        return preg_match('~\A(?:'.$letter.'|'.self::LATIN_TEXT.')+\z~u', $sn)
            // Huruf Latin dan aksara lain dalam satu kata adalah pola penyamaran.
            && ! preg_match('~['.self::LATIN.'][\x{300}-\x{36F}]?(?=['.self::SCRIPT.'])\p{L}|(?=['.self::SCRIPT.'])\p{L}\p{M}{0,3}['.self::LATIN.']~u', $sn);
    }
}
