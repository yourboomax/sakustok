<?php

namespace App\Support;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Platform, jenis layanan dan label paket sosial media dalam bahasa pembeli.
 *
 * Satu spesifikasi ditulis dengan belasan cara di daftar pemasok ("R30", "REFILL 30D", "30 Days Refill"), jadi setiap
 * potongan nama dipetakan ke satu label. Potongan yang tidak membantu pembeli memilih dibuang.
 */
final class SocialService
{
    /** Kategori katalog pemasok dan nama platformnya. Kategori lain berarti platformnya belum dikenal. */
    public const PLATFORMS = [
        'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'facebook' => 'Facebook', 'threads' => 'Threads',
        'twitter' => 'X (Twitter)', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'linkedin' => 'LinkedIn', 'discord' => 'Discord',
        'spotify' => 'Spotify', 'twitch' => 'Twitch', 'kick' => 'Kick', 'snapchat' => 'Snapchat', 'pinterest' => 'Pinterest',
        'soundcloud' => 'SoundCloud', 'shopee' => 'Shopee', 'lazada' => 'Lazada', 'reddit' => 'Reddit', 'tumblr' => 'Tumblr', 'quora' => 'Quora',
        'vk' => 'VK', 'capcut' => 'CapCut', 'snackvideo' => 'SnackVideo', 'likee' => 'Likee', 'rumble' => 'Rumble', 'truth-social' => 'Truth Social',
        'bluesky' => 'Bluesky', 'roblox' => 'Roblox', 'google-maps' => 'Google Maps', 'play-store' => 'Play Store', 'apple-music' => 'Apple Music',
        'deezer' => 'Deezer', 'audiomack' => 'Audiomack', 'github' => 'GitHub', 'line' => 'LINE', 'vimeo' => 'Vimeo', 'website' => 'Website',
        'lainnya' => 'Platform lain',
    ];

    /** Jenis layanan yang dapat dipilih pembeli. Urutan ini juga urutan tampilnya. */
    public const TYPES = [
        'followers' => 'Followers', 'likes' => 'Likes', 'views' => 'Views', 'komentar' => 'Komentar', 'subscriber' => 'Subscriber', 'member' => 'Member',
        'plays' => 'Plays', 'share' => 'Share', 'save' => 'Save', 'repost' => 'Repost', 'story' => 'Story', 'vote' => 'Vote', 'traffic' => 'Traffic',
        'installs' => 'Unduhan', 'boost' => 'Boost', 'bot' => 'Bot start', 'lainnya' => 'Layanan lain',
    ];

    /** Contoh tujuan menurut jenis layanan. Pemasok hanya meminta "tautan atau username", jadi ini panduan, bukan aturan. */
    private const TARGETS = [
        'followers' => 'Username atau tautan profil publik', 'subscriber' => 'Tautan channel', 'member' => 'Tautan grup, channel, atau server',
        'plays' => 'Tautan lagu, album, playlist, atau siaran', 'vote' => 'Tautan polling', 'traffic' => 'Alamat halaman yang dikunjungi',
        'installs' => 'Tautan aplikasi', 'boost' => 'Tautan server atau channel', 'bot' => 'Username atau tautan bot', 'story' => 'Username akun publik',
    ];

    public static function target(?string $type): string
    {
        return self::TARGETS[$type ?? ''] ?? 'Tautan postingan, video, atau halaman sesuai nama layanan';
    }

    /** Urutan pencarian penting: "comment likes" adalah layanan komentar, dan "review" memuat kata "view". */
    private const TYPE_WORDS = [
        'bot' => ['bot start', 'bot activity'], 'komentar' => ['comment', 'komen'], 'followers' => ['followe', 'pengikut', ' follow ', '-follow '], 'subscriber' => ['subscriber', 'subs ', ' sub '],
        'member' => ['member', 'join'], 'review' => ['review', 'rating', 'ulasan', 'testimoni'],
        'likes' => ['like', 'love', 'heart', 'reaction', 'upvote'], 'views' => ['view', 'watch', 'tayang', 'impression'], 'share' => ['share', 'repin'],
        'save' => ['save', 'simpan', 'bookmark', 'favorit', 'favs'], 'repost' => ['repost', 'retweet', 'reblog'], 'story' => ['story', 'stories'],
        'vote' => ['vote', 'poll'], 'plays' => ['play', 'stream', 'listen'], 'traffic' => ['traffic', 'visitor', 'pengunjung', 'click'],
        'installs' => ['install', 'download'], 'boost' => ['boost', 'nitro'],
    ];

    /** Kata platform yang dapat salah terbaca sebagai jenis layanan, misalnya "Play Store" sebagai Plays. */
    private const PLATFORM_WORDS = ['play-store' => ['play store', 'playstore', 'google play'], 'likee' => ['likee'], 'website' => ['web ']];

    private const LIVE = '/live\s*-?\s*stream(ing|s)?|online\s+stream(ing|s)?/u';

    /** Yang paling menentukan keputusan pembeli tampil lebih dahulu. */
    private const RANKS = ['rule', 'refill', 'drop', 'start', 'speed', 'quality', 'content', 'location', 'other'];

    /** Hanya boleh tampil sekali per layanan. */
    private const SINGLE = ['refill', 'drop', 'start', 'speed'];

    private const MAX_TAGS = 5;

    /** Label bebas yang lebih panjang biasanya kalimat promosi. */
    private const MAX_OTHER = 42;

    /** Syarat tujuan yang ditulis pemasok di nama paket. Mengabaikannya membuat pesanan gagal. */
    private const RULES = [
        '/\bonly\s+indonesian?\s+links?\b/i' => 'Khusus tautan Indonesia', '/\bonly\s+thai(?:land)?\s+links?\b/i' => 'Khusus tautan Thailand',
        '/\bpublic\s+links?\s+only\b/i' => 'Khusus tautan publik', '/\bonly\s+(?:for\s+)?groups?\b/i' => 'Khusus grup',
        '/\b(?:disable|turn\s*off)\b.*\bflag\b/i' => 'Matikan Flag for review', '/\bonly\s+reels?\b|\breels?\s+only\b/i' => 'Khusus Reels',
        '/\bfor\s+videos?\s+only\b|\bvideos?\s+only\b/i' => 'Khusus video', '/\bonly\s+photos?\b|\bphotos?\s+only\b/i' => 'Khusus foto',
        '/\bprofiles?\s+only\b/i' => 'Khusus profil', '/\b(?:fan\s*)?pages?\s+only\b/i' => 'Khusus halaman', '/\bonly\s+username\b/i' => 'Tujuan berupa username',
        '/\blast\s+story\s+only\b/i' => 'Khusus story terakhir', '/\bclips?\s+only\b/i' => 'Khusus klip', '/\btracks?\s+only\b/i' => 'Khusus lagu',
        '/\bopen\s+live\s*stream\s+before\b/i' => 'Siaran harus sudah aktif', '/\bone\s+keyword\s+only\b/i' => 'Satu kata kunci',
    ];

    private const COUNTRIES = [
        'usa' => 'Amerika', 'us' => 'Amerika', 'united states' => 'Amerika', 'america' => 'Amerika', 'american' => 'Amerika', 'uk' => 'Inggris',
        'united kingdom' => 'Inggris', 'england' => 'Inggris', 'brazil' => 'Brasil', 'brasil' => 'Brasil', 'brazilian' => 'Brasil',
        'indonesia' => 'Indonesia', 'indonesian' => 'Indonesia', 'india' => 'India', 'indian' => 'India', 'thailand' => 'Thailand',
        'thai' => 'Thailand', 'vietnam' => 'Vietnam', 'vietnamese' => 'Vietnam', 'turkey' => 'Turki', 'türkiye' => 'Turki', 'turkish' => 'Turki',
        'russia' => 'Rusia', 'russian' => 'Rusia', 'japan' => 'Jepang', 'japanese' => 'Jepang', 'korea' => 'Korea', 'korean' => 'Korea',
        'south korea' => 'Korea', 'germany' => 'Jerman', 'german' => 'Jerman', 'france' => 'Prancis', 'french' => 'Prancis', 'spain' => 'Spanyol',
        'spanish' => 'Spanyol', 'italy' => 'Italia', 'italian' => 'Italia', 'philippines' => 'Filipina', 'filipino' => 'Filipina',
        'malaysia' => 'Malaysia', 'arab' => 'Arab', 'arabic' => 'Arab', 'saudi arabia' => 'Arab Saudi', 'saudi' => 'Arab Saudi', 'europe' => 'Eropa',
        'eu' => 'Eropa', 'asia' => 'Asia', 'asian' => 'Asia', 'latin america' => 'Amerika Latin', 'latin' => 'Amerika Latin', 'africa' => 'Afrika',
        'african' => 'Afrika', 'north africa' => 'Afrika Utara', 'nigeria' => 'Nigeria', 'nigerian' => 'Nigeria', 'canada' => 'Kanada',
        'australia' => 'Australia', 'egypt' => 'Mesir', 'egyptian' => 'Mesir', 'sweden' => 'Swedia', 'mexico' => 'Meksiko', 'mexican' => 'Meksiko',
        'china' => 'Tiongkok', 'chinese' => 'Tiongkok', 'belgium' => 'Belgia', 'netherlands' => 'Belanda', 'dutch' => 'Belanda',
        'greece' => 'Yunani', 'greek' => 'Yunani', 'morocco' => 'Maroko', 'moroccan' => 'Maroko', 'argentina' => 'Argentina', 'taiwan' => 'Taiwan',
        'portugal' => 'Portugal', 'ukraine' => 'Ukraina', 'colombia' => 'Kolombia', 'switzerland' => 'Swiss', 'denmark' => 'Denmark',
        'norway' => 'Norwegia', 'south africa' => 'Afrika Selatan', 'ireland' => 'Irlandia', 'poland' => 'Polandia', 'polish' => 'Polandia',
        'romania' => 'Rumania', 'bangladesh' => 'Bangladesh', 'qatar' => 'Qatar', 'chile' => 'Cile', 'austria' => 'Austria', 'belarus' => 'Belarus',
        'costa rica' => 'Kosta Rika', 'pakistan' => 'Pakistan', 'new zealand' => 'Selandia Baru', 'peru' => 'Peru', 'finland' => 'Finlandia',
        'singapore' => 'Singapura', 'kuwait' => 'Kuwait', 'uae' => 'Uni Emirat Arab', 'iran' => 'Iran', 'iraq' => 'Irak', 'israel' => 'Israel',
        'bahrain' => 'Bahrain', 'algeria' => 'Aljazair', 'tunisia' => 'Tunisia', 'hungary' => 'Hungaria', 'czech' => 'Ceko',
        'czech republic' => 'Ceko', 'hong kong' => 'Hong Kong', 'cambodia' => 'Kamboja', 'nepal' => 'Nepal', 'sri lanka' => 'Sri Lanka',
        'kenya' => 'Kenya', 'ghana' => 'Ghana', 'venezuela' => 'Venezuela', 'ecuador' => 'Ekuador', 'oman' => 'Oman', 'global' => 'Global',
        'worldwide' => 'Global', 'world wide' => 'Global', 'ww' => 'Global', 'international' => 'Global',
    ];

    private const ACRONYMS = ['VIP', 'USA', 'SEO', 'API', 'CTR', 'FAQ', 'UGC', 'GEO', 'RSS', 'URL', 'IOS', 'APK', 'SMS', 'UAE', 'ASMR', 'IGTV', 'VOD', 'ADS', 'PC'];

    /** Kode server, ajakan, nama sistem pemasok dan pengulangan rentang jumlah. Jumlah minimum dan maksimum tampil sebagai angka tersendiri. */
    private const NOISE = '/^(?:(?:almost|\d+(?:-\d+)?%)\s*(?:stable\s*)?concurrent.*|%?\d*%?\s*stable|almost|cheap(?:est)?(?:\s*server.*)?|new|update[d]?|working|works\s*on\s*all.*'
        .'|all\s*(?:links?|types?|videos?)|s\s*\d*|server\s*\d*|different|api\s*v?\d*|apps?\s*data|(?:page|global|world)\s*data|spam\s*(?:on|off).*|spam\s*flag.*|best(?:\s*for\s*seo|\s*[-\s]*speed)?'
        .'|fast\s*service|latest\s*service|recommended|hot|package|(?:own|main|old|new|promo)?\s*(?:service|server|panel|provider)s?|exclusive(?:\s*service)?|promo|sale|quality|unlimited'
        .'|unlimited\s*length|note|emergency|system\b.*|b|m|x|order|100%\s*safe)$/i';

    /** Tanpa ekstensi intl, kelas ini tersedia lewat polyfill yang dibawa framework. */
    public static function plain(string $text): string
    {
        // Kode sistem pemasok bertanda dagang bukan nama layanan. Tanda daur ulang sesudah lama waktu berarti masa refill.
        $text = (string) preg_replace(['/\bR[A-Z]{2}(?:-[A-Z]{2,3})?™\s*-?\s*/u', '/(\d+)\s*(?:days?|hari|d)\s*♻/iu', '/life\s*time\s*♻/iu', '/™/u'], ['', '$1 Days Refill ', 'Lifetime Refill ', ''], $text);
        // Huruf tebal Unicode kembali menjadi huruf biasa, lalu emoji, bendera, tanda gabungan dan karakter tak terlihat dibuang.
        $text = strtr(Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text, ['İ' => 'I', 'ı' => 'i', 'ꝏ' => '∞']);
        $text = (string) preg_replace('/[\x{1F000}-\x{1FAFF}\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{2500}-\x{27BF}\x{2900}-\x{297F}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\p{Mn}\p{Me}\p{Cf}]/u', ' ', $text);

        return Str::squish((string) preg_replace(['/[–—]/u', '/\[\s*\]|\(\s*\)/u'], ['-', ''], $text));
    }

    /**
     * Judul bersih dan label spesifikasinya, dipisah " · " agar dapat ditampilkan sebagai satu nama maupun beberapa label.
     *
     * @return array{type: ?string, name: string} type null berarti jenis layanannya tidak dijual
     */
    public static function describe(string $platform, string $group, string $name): array
    {
        $parts = self::parts($name);
        $type = self::type($platform, $group, $name, $parts);
        // "[VIP, Female]" berisi dua label. Koma di angka seperti "1,000" tidak dipecah.
        $segments = array_merge(...array_map(fn (string $text) => preg_split('/\s*,\s*(?=\p{L})/u', $text) ?: [], [...$parts['brackets'], ...$parts['parts']]));
        $title = self::title($parts['title']);
        // Sebagian nama hanya berisi kode, misalnya "SLOW SB". Platform dan jenisnya ditulis supaya tetap dapat dikenali.
        if (! self::recognizable($title, $platform)) {
            $title = Str::squish(($platform === 'lainnya' ? '' : self::label($platform)).' '.($type === 'lainnya' ? '' : self::TYPES[$type] ?? '').' '.$title);
        }
        $live = preg_match('/\blive\b/iu', $title.' '.$group) === 1;

        return ['type' => $type === 'review' ? null : $type, 'name' => Str::limit(implode(' · ', [Str::limit($title, 90, ''), ...self::tags($segments, $live)]), 190, '')];
    }

    public static function label(string $platform): string
    {
        return self::PLATFORMS[$platform] ?? $platform;
    }

    /** @return array{title: string, parts: list<string>, brackets: list<string>} */
    private static function parts(string $name): array
    {
        $clean = self::plain($name);
        preg_match_all('/\[([^\]]+)\]/u', $clean, $brackets);
        $parts = preg_split('/\s*[|~]\s*|\s+[•»]\s+/u', (string) preg_replace('/\s*\[[^\]]+\]\s*/u', ' ', $clean)) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), fn (string $part) => preg_match('/[\p{L}\p{N}]/u', $part) === 1));

        return ['title' => (string) array_shift($parts), 'parts' => $parts, 'brackets' => $brackets[1]];
    }

    /**
     * Dicari dari bagian yang paling dekat dengan isi layanan: judul, potongan sesudahnya, isi kurung siku, lalu nama kelompok.
     * Kurung siku sering menyebut jenis lain sebagai spesifikasi, dan kelompok pemasok sering campur.
     */
    private static function type(string $platform, string $group, string $name, array $parts): string
    {
        $words = [mb_strtolower(self::label($platform)), ...(self::PLATFORM_WORDS[$platform] ?? [])];
        $texts = array_map(fn (string $text) => ' '.mb_strtolower($text).' ', [$parts['title'], ...$parts['parts'], ...$parts['brackets'], self::plain($group), self::plain($name)]);
        $live = (bool) preg_grep(self::LIVE, $texts);
        // "Live stream" berarti penonton siaran, sedangkan kata "stream" juga milik pemutaran lagu.
        $texts = array_map(fn (string $text) => (string) preg_replace(self::LIVE, ' live ', $text), $texts);
        foreach ([true, false] as $stripped) {
            foreach ($texts as $text) {
                $text = $stripped ? str_replace($words, ' ', $text) : $text;
                foreach (self::TYPE_WORDS as $type => $needles) {
                    if (Str::contains($text, $needles)) {
                        return $type;
                    }
                }
            }
        }

        return $live ? 'views' : 'lainnya';
    }

    private static function recognizable(string $title, string $platform): bool
    {
        $text = ' '.mb_strtolower($title).' ';

        return $title !== '' && (Str::contains($text, explode(' ', mb_strtolower(str_replace(['(', ')'], '', self::label($platform)))))
            || Str::contains($text, array_merge(...array_values(self::TYPE_WORDS))));
    }

    private static function title(string $title): string
    {
        // Ejaan merek yang benar, tanpa tanda hubung pemisah: "Youtube - VIEWS" menjadi "YouTube Views".
        foreach (self::PLATFORMS as $brand) {
            $brand = $brand === 'X (Twitter)' ? 'Twitter' : $brand;
            $title = (string) preg_replace_callback('/\b'.preg_quote($brand, '/').'\b(\s*-\s+)?/iu', fn (array $match) => $brand.(isset($match[1]) ? ' ' : ''), $title);
        }
        // Rentang jumlah tampil sebagai angka tersendiri dan dapat berubah, jadi tidak boleh tertinggal di judul.
        $title = (string) preg_replace(['/\b(?:min|max)(?:imum)?\s*[:\-]?\s*[\d.,]+\s*[kmb]?\b/iu', '/\bserver\s*#?\d+\b|\bcheapest\b|\bprovider\b|\s-\s*s\d+\b|\(\s*per\s+1000\s*\)/iu', '/\AIG\b/u'], [' ', ' ', 'Instagram'], $title);
        // Sebagian judul terpotong di tengah label seperti "Data]". Jangan tinggalkan kurung atau pemisah yatim di kartu.
        $title = (string) preg_replace(['/^\s*Data\]\s*/iu', '/[\[\]]|\s*-{2,}\s*/u'], ' ', $title);
        $title = self::soften(self::balance($title), array_values(self::PLATFORMS));

        return Str::squish((string) preg_replace('/\A[^\p{L}\p{N}]+|[^\p{L}\p{N})+%]+\z/u', '', $title));
    }

    /**
     * @param  list<string>  $segments
     * @return list<string>
     */
    private static function tags(array $segments, bool $live): array
    {
        $tags = [];
        foreach ($segments as $segment) {
            [$kind, $label] = self::tag($segment, $live) ?? [null, null];
            if ($kind !== null) {
                $tags[in_array($kind, self::SINGLE, true) ? $kind : mb_strtolower($label)] ??= [array_search($kind, self::RANKS, true), $label];
            }
        }
        uasort($tags, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_values(array_column(array_slice($tags, 0, self::MAX_TAGS), 1));
    }

    /** @return array{0: string, 1: string}|null jenis label dan tulisannya */
    private static function tag(string $segment, bool $live): ?array
    {
        $text = Str::squish(self::balance((string) preg_replace(['/\A[^\p{L}\p{N}(∞%+]+/u', '/[\s\-~|•·:.{}]+\z/u', '/\Aquality\s*:\s*/iu'], '', $segment)));
        foreach (self::RULES as $pattern => $label) {
            if (preg_match($pattern, $text)) {
                return ['rule', $label];
            }
        }
        // Pembatalan tidak tersedia di SakuStok, jadi janji pemasok tentang itu tidak diteruskan.
        if ($text === '' || preg_match('/\A(?:min|max)(?:imum|imal)?\b|cancel/iu', $text) || preg_match(self::NOISE, $text)) {
            return null;
        }

        return self::refill($text) ?? self::drop($text) ?? self::start($text) ?? self::speed($text) ?? self::quality($text)
            ?? self::content($text) ?? self::location($text) ?? self::other($text, $live);
    }

    private static function refill(string $text): ?array
    {
        if (preg_match('/^(?:no|non|tanpa|without)[\s-]*refill\b|^nr$|^(?:no|tidak)\s+(?:bergaransi|garansi|guarantee|warranty)$|^(?:refill|garansi|guarantee|warranty)\s*:?\s*(?:no|none|tidak|0|false)\b/i', $text)) {
            return ['refill', 'Tanpa refill'];
        }
        if (preg_match('/lifetime|life\s*time|selamanya|forever|∞/iu', $text) && preg_match('/refill|garansi|guarant|^(?:life\s*time|[rg]?\s*∞)$/iu', $text)) {
            return ['refill', 'Refill selamanya'];
        }
        if (preg_match('/^(?:(?:auto\s*)?refill|garansi(?:\s*refill)?|guarantee|warranty)\s*:?\s*(\d+)\s*(?:d|days?|hari)?\b|^a?[rg]\s*-?\s*(\d+)\s*(?:d|days?|hari)?$|^(\d+)\s*(?:d|days?|hari)\s*(?:auto\s*)?(?:refil+|guarantee|garansi|warranty)\b/i', $text, $match)) {
            $days = (int) (($match[1] ?? '') ?: (($match[2] ?? '') ?: ($match[3] ?? 0)));

            return $days > 0 && $days <= 3650 ? ['refill', 'Refill '.$days.' hari'] : null;
        }

        return preg_match('/^(?:auto\s*)?refill(?:\s*(?:button|available|enabled?|yes))?$|^refill\s*:\s*yes$/i', $text) ? ['refill', 'Ada refill'] : null;
    }

    private static function drop(string $text): ?array
    {
        return match (true) {
            preg_match('/^(?:no|non|zero|tanpa)[\s-]*drops?\b|^nd$|^drops?\s*:?\s*(?:no|none|zero|0%?)$/i', $text) === 1 => ['drop', 'Tanpa drop'],
            preg_match('/^(?:very\s*|super\s*)?(?:low|less)[\s-]*drops?\b|^ld$|^drops?\s*:?\s*(?:very\s*)?low/i', $text) === 1 => ['drop', 'Drop rendah'],
            preg_match('/^high[\s-]*drops?\b|^drops?\s*:?\s*high/i', $text) === 1 => ['drop', 'Drop tinggi'],
            default => null,
        };
    }

    private static function start(string $text): ?array
    {
        if (preg_match('/^(?:super\s*)?instant(?:\s*start)?$|^(?:mulai|start(?:\s*times?)?)\s*:?\s*(?:super\s*)?instant/i', $text)) {
            return ['start', 'Mulai instan'];
        }

        if (! preg_match('/^(?:mulai|start(?:\s*time)?)\s*:?\s*(.+)$/i', $text, $match) && ! preg_match('/^(0\s*-\s*\d+\s*\p{L}+\.?)$/iu', $text, $match)) {
            return null;
        }

        // "0-12 hrs" tanpa keterangan selalu berarti waktu tunggu sebelum layanan berjalan.
        return ($duration = self::duration($match[1])) === null ? null : ['start', 'Mulai '.$duration];
    }

    private static function speed(string $text): ?array
    {
        if (preg_match('/^(?:speed\s*:?\s*)?(?:(?:super|very|ultra)\s*-?\s*)?fast(?:\s*(?:speed|work|start|complete[d]?|delivery|completed))?$|^speed\s*:?\s*(?:super\s*)?instant/i', $text)) {
            return ['speed', 'Cepat'];
        }
        // "Speed: 10M/Day - SUPER FAST" tetap dibaca angkanya.
        $text = (string) preg_replace('/\s*[->]\s*(?:super\s*|ultra\s*)?fast\b.*$/i', '', $text);
        if (preg_match('/^slow$/i', $text)) {
            return ['speed', 'Lambat'];
        }
        if (preg_match('/^speed\s*:?\s*(?:natural(?:ly)?|organic)/i', $text)) {
            return ['speed', 'Kecepatan alami'];
        }
        $amount = '[\d.,]+\s*[km]?\+?(?:\s*-\s*[\d.,]+\s*[km]?\+?)?';
        // Tanpa satuan, angka hanya dibaca sebagai kecepatan bila didahului kata "speed" atau "day".
        if (! preg_match('/^(?<word>(?:day\s*)?speed|day|daily)?\s*:?\s*(?<limit>up\s*to|upto|hingga)?\s*\+?(?<amount>'.$amount.')\s*(?:(?:\/|per)?\s*(?<unit>d|days?|hari|h|hrs?|hours?|jam|min|mins|minutes?|menit))?$/i', $text, $match)
            || (($match['word'] ?? '') === '' && preg_match('/(?:\/|\bper\b)/i', $text) !== 1)) {
            return null;
        }
        $unit = match (true) {
            preg_match('/^(?:h|jam)/i', $match['unit'] ?? '') === 1 && strcasecmp($match['unit'], 'hari') !== 0 => 'jam',
            preg_match('/^m/i', $match['unit'] ?? '') === 1 => 'menit',
            default => 'hari',
        };

        return ['speed', (($match['limit'] ?? '') === '' ? '' : 'Hingga ').strtoupper((string) preg_replace('/\s+/', '', $match['amount'])).'/'.$unit];
    }

    private static function quality(string $text): ?array
    {
        return match (true) {
            preg_match('/^(?:no|non|not|without|tanpa)[\s-]*(?:fake|bots?)\b/i', $text) === 1 => ['quality', 'Tanpa akun bot'],
            preg_match('/\b(?:real|human)[\s-]*look|^fake\b|^semi[\s-]*real/i', $text) === 1 => ['quality', 'Bukan akun asli'],
            preg_match('/\breal\s*(?:&|\+|and|\/|-)?\s*bots?\b/i', $text) === 1 => ['quality', 'Akun asli dan bot'],
            preg_match('/^(?:100%\s*)?bots?(?:\s*(?:accounts?|data|hq|quality|profiles?))?$/i', $text) === 1 => ['quality', 'Akun bot'],
            preg_match('/^(?:hq\s*)?(?:100%\s*)?premium(?:\s*(?:accounts?|users?))?$/i', $text) === 1 => ['quality', 'Akun premium'],
            preg_match('/^(?:100%\s*)?real\b(?!\s*(?:time|likes?|views?|social|quality))|\b100%\s*real\b(?!\s*(?:time|likes?|views?))|real\s*(?:&|and)\s*active|buzzer\s*real|real\s*buzzer|\breal\s*(?:accounts?|users?|people)\b/i', $text) === 1 => ['quality', 'Akun asli'],
            preg_match('/^(?:super\s*|ultra\s*)?hq\b|(?:high|best|good|top)[\s-]*quality|^high$|premium\s*quality/i', $text) === 1 => ['quality', 'Kualitas tinggi'],
            preg_match('/^lq\b|low[\s-]*quality|^low$/i', $text) === 1 => ['quality', 'Kualitas rendah'],
            preg_match('/^mix(?:ed)?\b/i', $text) === 1 => ['quality', 'Kualitas campuran'],
            preg_match('/\bold\s*accounts?\b/i', $text) === 1 => ['quality', 'Akun lama'],
            preg_match('/\bactive\s*(?:accounts?|users?)\b/i', $text) === 1 => ['quality', 'Akun aktif'],
            preg_match('/^(?:female|women|wanita|perempuan)$/i', $text) === 1 => ['quality', 'Akun perempuan'],
            preg_match('/^(?:male|men|pria|laki-laki)$/i', $text) === 1 => ['quality', 'Akun laki-laki'],
            default => null,
        };
    }

    private static function content(string $text): ?array
    {
        return match (true) {
            preg_match('/^custom(?:\s*(?:comments?|keywords?|text))?$/i', $text) === 1 => ['content', 'Isi sendiri'],
            preg_match('/^random(?:\s*(?:comments?|text))?$/i', $text) === 1 => ['content', 'Isi acak'],
            default => null,
        };
    }

    private static function location(string $text): ?array
    {
        $value = mb_strtolower(trim((string) preg_replace('/^(?:location|country|negara|lokasi|target(?:ed)?)\s*:?\s*/i', '', $text)));
        // "USA - UK" menjadi "Amerika, Inggris" hanya bila semua bagiannya negara yang dikenal.
        $parts = array_map(fn (string $part) => self::COUNTRIES[$part] ?? null, preg_split('/\s*(?:-|\/|&|,|\band\b)\s*/u', $value) ?: []);

        if ($parts === [] || in_array(null, $parts, true)) {
            return preg_match('/^(?:location|country|negara|lokasi)\s*:\s*(\p{L}[\p{L} ]{2,28})$/iu', $text, $match) ? ['location', self::soften($match[1])] : null;
        }

        return ['location', implode(', ', array_unique($parts))];
    }

    private static function other(string $text, bool $live): ?array
    {
        if (preg_match('/^(?:stay\s*time\s*:?\s*|speed\s*:?\s*for\s+)?(.+)$/i', $text, $match) && ($duration = self::duration($match[1])) !== null) {
            return ['other', $live ? 'Durasi '.$duration : $duration];
        }
        $text = trim($text, " :-\t");
        // Sisa kode, angka atau aksara yang tidak dapat dibaca pembeli Indonesia tidak membantu memilih.
        if (preg_match('/[A-Za-z]{2}/', $text) !== 1 || preg_match('/[^\x20-\x7E\x{C0}-\x{24F}∞]/u', $text) === 1) {
            return null;
        }
        if (preg_match('/^watch\s*time\s*:?\s*(\d+(?:\s*-\s*\d+)?)\s*(s|secs?|seconds?|detik|m|mins?|minutes?|menit)$/i', $text, $match)) {
            return ['other', 'Ditonton '.preg_replace('/\s*-\s*/', '-', $match[1]).(preg_match('/^m/i', $match[2]) ? ' menit' : ' detik')];
        }
        $text = self::soften($text);

        return mb_strlen($text) > self::MAX_OTHER || preg_match('/\bprovider\b/i', $text) ? null : ['other', $text];
    }

    /** "0 - 1 Hrs" menjadi "0-1 jam". Null bila bukan lama waktu. */
    private static function duration(string $value): ?string
    {
        if (! preg_match('/^((?:\d+(?:[.,]\d+)?|∞)(?:\s*-\s*\d+(?:[.,]\d+)?)?)\s*(m|mins?|minutes?|menit|h|hr|hrs|hours?|jam|d|days?|hari)\.?$/iu', trim($value), $match)) {
            return null;
        }
        $unit = match (true) {
            preg_match('/^m/i', $match[2]) === 1 => 'menit',
            preg_match('/^(?:hari|d)/i', $match[2]) === 1 => 'hari',
            default => 'jam',
        };

        return preg_replace('/\s*-\s*/', '-', $match[1]).' '.$unit;
    }

    /** "OWN PLAYLIST" menjadi "Own Playlist". Singkatan dan merek yang memang kapital tetap. */
    private static function soften(string $text, array $keep = []): string
    {
        return (string) preg_replace_callback('/\b\p{Lu}{3,}\b/u', fn (array $match) => in_array($match[0], [...self::ACRONYMS, ...$keep], true)
            ? $match[0] : mb_convert_case($match[0], MB_CASE_TITLE), $text);
    }

    private static function balance(string $text): string
    {
        return substr_count($text, '(') === substr_count($text, ')') ? $text : Str::squish(str_replace(['(', ')'], ' ', $text));
    }
}
