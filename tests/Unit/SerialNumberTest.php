<?php

namespace Tests\Unit;

use App\Services\Suppliers\SerialNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fixture format SN produk disanitasi: angka, nama dan referensi diganti nilai fiktif
 * dengan struktur yang sama seperti SN pemasok sebenarnya.
 */
class SerialNumberTest extends TestCase
{
    /** Daftar persis dari temuan. '0812*3456*7890' terpisah karena tanpa kata kunci (phone_like). */
    private const BYPASSES = [
        'CS 1234-0812-3456-7890', 'WA 2026 0812 3456 7890', 'WA 0812_3456_7890', 'CS 0812,3456,7890',
        'WA +62_812_3456_7890', 'CS 006281234567890', 'WA +65 8123 4567', 'CS +1-555-123-4567', 'CS 021-5551234',
        '1234/wa.me/62812', '1234/t.me/toko', '1234/bit.ly/cs', '//wa.me/62812', 'tokosaya.com/cs',
        'sëller 123', 'whàtsapp 123', 'tèlegram 123', 'dİgiflazz 123', 'wà.me/123',
    ];

    public static function valid(): iterable
    {
        // Format produk.
        yield 'token PLN lengkap' => ['Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh'];
        yield 'token PLN tanpa label' => ['1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh'];
        yield 'token PLN berspasi' => ['1234 5678 9012 3456 7890/SITI AMINAH/R1M/900VA/14.2'];
        yield 'token PLN nama berinisial S.T.' => ['1234-5678/S.T.MEGASARI/R1/900VA'];
        yield 'token PLN nama memuat WA' => ['1234-5678/A.WA.MELATI/R1/900VA'];
        yield 'tagihan pascabayar dengan ADMIN' => ['REF:ABC123/ADMIN:2500/TAGIHAN:150000'];
        yield 'referensi pulsa operator' => ['R231224.1530.200123'];
        yield 'referensi pulsa panjang' => ['0041002318762419283'];
        yield 'voucher 16 digit' => ['1234567890123456'];
        yield 'voucher 16 digit berawalan 08' => ['0812345678901234'];
        yield 'voucher 20 digit berawalan 08' => ['08123456789012345678'];
        yield 'voucher 18 digit berawalan 628' => ['628123456789012345'];
        yield 'voucher berkelompok' => ['ABCD-EFGH-1234-5678'];
        yield 'voucher game dengan PIN' => ['Kode: X7KQ-PL29-ZT4M PIN: 4821'];
        yield 'top up game ID' => ['TRX 7712345 / ID 123456789(2001) / 86 Diamonds'];
        yield 'e-wallet' => ['DANA 2412241530123456 a.n. BUDI'];
        yield 'paket data' => ['SN:R1224153012/10GB/30 hari'];
        yield 'nomor pendek berawalan 08' => ['0812'];
        yield 'nomor 9 digit berawalan 08' => ['081234567'];
        // Unicode Latin dan batas.
        yield 'Unicode Latin' => ['Kode Ünïcødé José 123'];
        yield 'é prakomposisi' => ['Kode José 123'];
        yield 'tanda diakritik gabungan' => ["Jose\u{0301} 123"];
        yield 'tanda baca lain' => ['Ref#A1 (voucher) +bonus & 10%'];
        yield 'spasi di tepi dipertahankan' => [' 12345 '];
        yield 'satu karakter' => ['A'];
        yield 'panjang maksimum' => [str_repeat('9', 255)];
        yield 'panjang maksimum ASCII campuran' => [str_repeat('AB12', 63).'XYZ'];
        yield 'panjang maksimum multibyte' => [str_repeat('é', 255)];
        yield 'diawali tanda formula' => ['=SUM(1;2)'];
        // False positive tinjauan ronde 2.
        yield 'biaya admin dan referensi diawali 8' => ['ADMIN:2500 / REF 8123456789'];
        yield 'bestseller' => ['BESTSELLER-2026-ABCD'];
        yield 'aksara Thai' => ['รหัส 12345'];
        // Dahulu ditahan sebagai unicode. Aksara Jawa tidak menyerupai Latin.
        yield 'aksara Jawa' => ['ꦱꦏꦸ 12345'];
        yield 'aksara Han' => ['兑换码 ABCD-1234'];
        yield 'biaya admin ribuan bertitik' => ['ADMIN: Rp 2.500; TAGIHAN 150000'];
        yield 'token PLN dengan kelompok 0812 dan nama WA' => ['1234-0812-3456-7890-1111/SITI WA/R1/900VA'];
        yield 'jam dan nominal' => ['08:12:34, 5000/10'];
        yield 'penjumlahan bonus' => ['100+20 Diamonds'];
    }

    #[DataProvider('valid')]
    public function test_valid_serial_is_kept_exactly(string $sn): void
    {
        $this->assertSame([$sn, null], SerialNumber::inspect($sn));
        $this->assertSame($sn, SerialNumber::safe($sn));
    }

    public static function held(): iterable
    {
        yield 'kosong' => ['', 'missing'];
        yield 'hanya spasi' => ['   ', 'invalid'];
        yield 'hanya tanda baca' => ['---', 'invalid'];
        yield 'melebihi batas' => [str_repeat('9', 256), 'invalid'];
        yield 'melebihi batas multibyte' => [str_repeat('é', 256), 'invalid'];
        yield 'baris baru' => ["1234\n5678", 'invalid'];
        yield 'carriage return' => ["1234\r5678", 'invalid'];
        yield 'tab' => ["1234\t5678", 'invalid'];
        yield 'NUL' => ["1234\x005678", 'invalid'];
        yield 'escape ANSI' => ["\e[31m1234", 'invalid'];
        yield 'zero width space' => ["1234\u{200B}5678", 'invalid'];
        yield 'zero width space pendek' => ["12\u{200B}34", 'invalid'];
        yield 'bidi override' => ["1234\u{202E}5678", 'invalid'];
        yield 'bidi override di awal' => ["\u{202E}123", 'invalid'];
        yield 'pemisah baris Unicode' => ["1234\u{2028}5678", 'invalid'];
        yield 'spasi tak putus' => ["1234\u{00A0}5678", 'invalid'];
        yield 'spasi Unicode tak lazim' => ["1234\u{3000}5678", 'invalid'];
        yield 'UTF-8 rusak' => ["1234\xff", 'invalid'];
        yield 'tag HTML' => ['<b>1234</b>', 'invalid'];
        yield 'backtick' => ['`1234`', 'invalid'];
        yield 'kurung kurawal' => ['{{ 1234 }}', 'invalid'];
        yield 'garis miring terbalik' => ['12\\34', 'invalid'];
        yield 'akun Telegram' => ['@tokoku 12345', 'invalid'];
        // Kontak: kata kunci kuat, URL dan domain pemendek.
        yield 'nama seller' => ['Seller Budi 12345', 'contact'];
        yield 'tautan wa.me' => ['https://wa.me/62812', 'contact'];
        yield 'tautan promo' => ['Promo http://diskon.example', 'contact'];
        yield 'domain' => ['www.toko.id 1234', 'contact'];
        yield 'Digiflazz' => ['digiflazz 12345', 'contact'];
        yield 'WhatsApp' => ['Order via WhatsApp 12345', 'contact'];
        yield 'seller dengan tanda gabungan' => ["Sel\u{0301}ler 12345", 'contact'];
        yield 'https' => ['https://example.com', 'contact'];
        yield 'www' => ['www.example.com', 'contact'];
        yield 'wa.me tanpa skema' => ['wa.me/6281234567890', 'contact'];
        yield 't.me' => ['t.me/tokoku', 'contact'];
        yield 'bit.ly' => ['klaim di bit.ly/cs-toko', 'contact'];
        yield 's.id' => ['info s.id/tokoku', 'contact'];
        yield 'linktr.ee' => ['linktr.ee/toko', 'contact'];
        yield 'tinyurl.com' => ['tinyurl.com/abc', 'contact'];
        // Kontak: nomor dengan +62.
        yield 'nomor internasional' => ['Hubungi +6281234567890', 'contact'];
        yield 'nomor internasional berspasi' => ['+62 812-3456-7890', 'contact'];
        yield 'nomor internasional berkurung' => ['+62 (812) 3456-7890', 'contact'];
        yield 'nomor internasional dua spasi' => ['+62  812-3456-7890', 'contact'];
        // Kontak: kata kunci lemah bersama nomor ponsel.
        // Dahulu 'WA 081234567890' dan 'CS 0812-3456-7890' berstatus phone_like; kebijakan baru
        // menganggap kata kunci lemah + nomor ponsel sebagai kontak.
        yield 'nomor ponsel di dalam teks' => ['WA 081234567890', 'contact'];
        yield 'nomor ponsel berpemisah' => ['CS 0812-3456-7890', 'contact'];
        yield 'WA 62 berpemisah' => ['WA 62812-3456-7890', 'contact'];
        yield 'CS pemisah tidak beraturan' => ['CS 0812-34567890', 'contact'];
        yield 'WA nomor berkurung' => ['WA: (0812) 3456-7890', 'contact'];
        yield 'CS garis miring' => ['CS 0812/3456/7890', 'contact'];
        yield 'CS WA nomor tanpa 0' => ['CS WA: 812-3456-7890', 'contact'];
        yield 'CS digit lebar penuh' => ['CS ０８１２３４５６７８９０', 'contact'];
        yield 'homoglif Kirill dengan kata kunci' => ["Hubungi \u{0455}\u{0435}ll\u{0435}r 123", 'contact'];
        // Bypass tinjauan ronde 2 (Gemini N-03).
        foreach (self::BYPASSES as $sn) {
            yield "bypass {$sn}" => [$sn, 'contact'];
        }
        yield 'bypass bintang' => ['0812*3456*7890', 'phone_like'];
        // Variasi dari pola yang sama.
        yield 'admin sebagai kontak' => ['ADMIN:0812-3456-7890', 'contact'];
        yield 'admin nomor tanpa 0' => ['ADMIN:812-3456-7890', 'contact'];
        yield 'admin nominal lalu nomor' => ['ADMIN:2500 / 0812 3456 7890', 'contact'];
        yield 'subdomain pemendek' => ['x.wa.me/62812', 'contact'];
        yield 'domain co.id' => ['1234/tokosaya.co.id', 'contact'];
        yield 'kata kunci berpemisah' => ['TELE-GRAM 123', 'contact'];
        yield 'kata kunci dengan angka' => ['wh4tsapp 123', 'contact'];
        yield 'reseller' => ['RESELLER 2026', 'contact'];
        yield 'kata kunci sesudah nomor' => ['1234-0812-3456-7890 CS', 'contact'];
        yield 'nomor asing tanpa kata kunci' => ['1234 / +65 8123 4567', 'contact'];
        yield 'garis bawah tanpa kata kunci' => ['0812_3456_7890', 'phone_like'];
        yield '0062 tanpa kata kunci' => ['006281234567890', 'phone_like'];
        // Bentuk nomor ponsel: tidak pasti kontak atau SN, ditahan untuk tinjauan.
        yield 'nomor ponsel' => ['081234567890', 'phone_like'];
        yield 'nomor ponsel tanpa 0' => ['81234567890', 'phone_like'];
        yield 'nomor ponsel 62' => ['6281234567890', 'phone_like'];
        yield 'nomor ponsel berspasi' => ['0812 3456 789', 'phone_like'];
        yield 'nomor ponsel berspasi lengkap' => ['0812 3456 7890', 'phone_like'];
        yield 'nomor ponsel tertanam' => ['1234 0812-3456-7890', 'phone_like'];
        yield 'nomor ponsel lebar penuh' => ['０８１２３４５６７８９０', 'phone_like'];
        // Unicode yang dapat menyamar atau mengubah urutan tampilan.
        yield 'Latin dan Thai dalam satu kata' => ['wรhatsap 12345', 'unicode'];
        yield 'tanda Thai berlebih' => ['ร'.str_repeat("\u{0E31}", 4).' 12345', 'unicode'];
        yield 'homoglif Kirill' => ["\u{0422}\u{041E}\u{041A}\u{0415}N 1234", 'unicode'];
        yield 'homoglif Yunani' => ["\u{0391}\u{0392}C 123", 'unicode'];
        yield 'Zalgo' => ['A'.str_repeat("\u{0301}", 50).'123', 'unicode'];
        yield 'dua tanda gabungan' => ["E\u{0301}\u{0301} 123", 'unicode'];
        yield 'huruf Ibrani' => ["1234-\u{05D0}\u{05D1}-5678", 'unicode'];
        yield 'huruf Arab' => ["1234 \u{0627}\u{0644} 5678", 'unicode'];
        yield 'huruf lebar penuh' => ['ＡＢＣ 123', 'unicode'];
        yield 'digit Arab-Indik' => ["\u{0661}\u{0662}\u{0663}", 'unicode'];
        yield 'tanda kali' => ["2\u{00D7}3", 'unicode'];
        yield 'emoji' => ["12345 \u{1F381}", 'unicode'];
    }

    #[DataProvider('held')]
    public function test_held_serial_reports_reason(string $sn, string $reason): void
    {
        $this->assertSame([null, $reason], SerialNumber::inspect($sn));
        $this->assertNull(SerialNumber::safe($sn));
    }

    public function test_product_type_decides_whether_other_scripts_are_expected(): void
    {
        foreach (['pulsa', 'data', 'ppob'] as $type) {
            $this->assertSame([null, 'unicode'], SerialNumber::inspect('รหัส 12345', $type));
            $this->assertSame(['Kode José 123', null], SerialNumber::inspect('Kode José 123', $type));
        }
        foreach (['game', 'voucher', 'streaming', null] as $type) {
            $this->assertSame(['รหัส 12345', null], SerialNumber::inspect('รหัส 12345', $type));
        }
        // Jenis produk tidak pernah melonggarkan deteksi kontak.
        $this->assertSame([null, 'contact'], SerialNumber::inspect('รหัส wa.me/62812', 'game'));
    }

    public function test_round_three_contact_and_voucher_fixtures(): void
    {
        foreach (['1234-0812-3456-7890', '0812-3456-7890-1234', '1234-0812-3456-7890-1111 CS',
            's-e-l-l-e-r 123', 's3ll3r 123', 'k-o-n-t-a-k 123', 'k0nt4k 123', 'SN123 +65 8123 4567',
            'REF1 +1-555-123-4567', 'toko.dev/cs', 'promo.vip/klaim', 'wa.toko.pro', 'klaim.click/bonus',
            'claim.ai?ref=123', '021-555-1234', '联系客服 12345'] as $sn) {
            $this->assertNull(SerialNumber::safe($sn, 'game'), $sn);
        }
        foreach (['ADMIN-00012345', 'REF-12345678', 'REF 9876543210', 'BESTSELLER-20261225',
            '1234-5678-9012-3456', '1234-5678-9012-3456-7890/BUDI/R1/1300VA/25,5 kWh',
            '1234-5678-9012-3456-7890/ADMIN:2500/R1'] as $sn) {
            $this->assertSame($sn, SerialNumber::safe($sn, 'voucher'), $sn);
        }
        $this->assertNull(SerialNumber::safe('ADMIN-00012345', 'pulsa'));
    }

    public static function round31Contacts(): iterable
    {
        foreach ([
            '客服 12345', '微信 12345678', '联系 12345', '联系客服', '联系客服 12345', '请联系客服：１２３４５', '微信:abc789',
            'toko.top/cs', 'promo.cfd/klaim', 'claim.icu/bonus', 'store.live/contact', 'game.fun/cs',
            'toko.top', 'promo.cfd', 'claim.icu', 'store.live', 'game.fun',
            'sub.promo.example/klaim', 'bonus.example?ref=1', 'https://x.example/a', 'x.example:443/a',
            'xn--fsq.xn--fiqs8s/cs', '商店。中国/客服', '例子.测试/兑换', 'ｔｏｋｏ．ｔｏｐ／ｃｓ',
            '1234-0812-3456-7890-1111/CS/R1', '1234-0812-3456-7890-1111/WA/R1/900VA',
            '1234-0812-3456-7890-1111/CS/R1/1300VA/25,5 kWh', '1234-0812-3456-7890-1111/BUDI/CS/R1',
        ] as $sn) {
            yield $sn => [$sn];
        }
    }

    #[DataProvider('round31Contacts')]
    public function test_contact_context_is_detected_across_categories(string $sn): void
    {
        foreach (['game', 'voucher', 'pulsa', 'data', 'ppob'] as $type) {
            $this->assertSame([null, 'contact'], SerialNumber::inspect($sn, $type));
        }
    }

    public static function round311Contacts(): iterable
    {
        foreach ([
            // R31-L1: host dan port tanpa garis miring, query atau fragmen.
            'toko.example:8080', 'sub.toko.example:443', '1234/toko.example:8080', 'toko.example:8080/R1',
            'SN toko.example:8080.', 'ｔｏｋｏ．ｅｘａｍｐｌｅ：８０８０',
            // R31-L1: label satu karakter, juga di posisi nama pelanggan PLN.
            '1234/a.b.com/R1/900VA', 'a.b.com', '1234/x.y.z.net/R1M/900VA', '1234/a.b.co.id/B1/1300VA',
            // R31-L1: label kontak pada segmen nama PLN.
            '1234-0812-3456-7890-1111/ADMIN/R1/900VA', '1234-0812-3456-7890-1111/CP/R1/900VA',
            '1234-0812-3456-7890-1111/CS TOKO/R1/900VA', '1234-0812-3456-7890-1111/TELP/R1/900VA',
            '1234-0812-3456-7890-1111/TLP/R1/900VA', '1234-0812-3456-7890-1111/DM/R1/900VA',
            '1234-0812-3456-7890-1111/CS BUDI/R1/900VA', '1234-0812-3456-7890-1111/ADMIN TOKO/R1/900VA',
            '1234-0812-3456-7890-1111/TELEPON/R1/900VA', '1234-0812-3456-7890-1111/CS-TOKO/R1/900VA',
            'Token: 1234-0812-3456-7890-1111/admin/R1/900VA/25,5 kWh',
        ] as $sn) {
            yield $sn => [$sn];
        }
    }

    #[DataProvider('round311Contacts')]
    public function test_round311_contact_edge_cases_are_held_across_categories(string $sn): void
    {
        foreach (['game', 'voucher', 'pulsa', 'data', 'ppob'] as $type) {
            $this->assertSame([null, 'contact'], SerialNumber::inspect($sn, $type), $type);
        }
    }

    public static function round311Legitimate(): iterable
    {
        foreach ([
            'ADMIN:2500 / REF 8123456789', 'ADMIN: Rp 2.500; TAGIHAN 150000',
            '1234-5678-9012-3456-7890/ADMIN:2500/R1', '1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh',
            '1234-5678/S.T.MEGASARI/R1/900VA', '1234-5678/A.WA.MELATI/R1/900VA',
            '1234-0812-3456-7890-1111/SITI WA/R1/900VA',
            // Nama yang hanya berawalan sama dengan label kontak.
            '1234-0812-3456-7890-1111/ADMINAH/R1/900VA', '1234-0812-3456-7890-1111/CSILLA DEWI/R1/900VA',
            '1234-0812-3456-7890-1111/IG NGURAH RAI/R1/900VA',
            // Jam, tanggal dan referensi angka bukan host.
            '08:12:34', '23.59:59', '25.12.2026 10:15:00', 'REF 12.30:45 WIB', 'R231224.1530:200123',
        ] as $sn) {
            yield $sn => [$sn];
        }
    }

    #[DataProvider('round311Legitimate')]
    public function test_round311_legitimate_serials_stay_byte_identical_across_categories(string $sn): void
    {
        foreach (['game', 'voucher', 'pulsa', 'data', 'ppob'] as $type) {
            $this->assertSame([$sn, null], SerialNumber::inspect($sn, $type), $type);
        }
    }

    public function test_round31_original_bytes_are_preserved(): void
    {
        foreach ([
            ['game', '兑换码 12345'], ['voucher', '星际联系站 5678'], ['game', '  A3-B9_X7/42  '],
            ['voucher', 'AB12.CD34-EF56'], ['pulsa', 'R231224.1530.200123'], ['data', 'SN:R123/10GB'],
            ['ppob', '1234-5678-9012-3456-7890/BUDI/R1/1300VA/25,5 kWh'],
            ['ppob', '1234-0812-3456-7890-1111/SITI WA/R1/900VA'],
            ['ppob', '1234-0812-3456-7890-1111/S.T.MEGASARI/R1/900VA'],
        ] as [$type, $sn]) {
            $this->assertSame([$sn, null], SerialNumber::inspect($sn, $type), $sn);
        }
    }

    public function test_non_string_serial_is_missing(): void
    {
        foreach ([null, 12345, 1.5, true, ['12345']] as $sn) {
            $this->assertSame([null, 'missing'], SerialNumber::inspect($sn));
        }
    }
}
