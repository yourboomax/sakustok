<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class TelegramAlerts
{
    public function __construct(private TelegramSignals $signals, private TelegramTransport $transport) {}

    public function run(bool $preview = false, bool $status = false, bool $retryFailed = false): string
    {
        $enabled = config('telegram_ops.enabled') === true;
        if (! $enabled && ! $preview && ! $status) {
            return 'Nonaktif';
        }

        $mode = TradingMode::current();
        $query = DB::table('telegram_ops')->where('environment', $mode);
        $row = $query->firstOrFail();
        $state = json_decode($row->incidents, true, flags: JSON_THROW_ON_ERROR);
        if ($status) {
            $label = ! $enabled ? 'Nonaktif' : ($this->transport->available() ? 'Aktif' : 'Simulasi tanpa pengiriman');
            $summary = $label." ($mode) | diperiksa $row->checked_at | terakhir $row->result | terkirim $row->sent_at";
            if ($row->available > now()->timestamp) {
                $summary .= ' | tunggu '.($row->available - now()->timestamp).' detik';
            }

            return $summary."\n".$row->incidents;
        }

        if (! $preview && ! $this->transport->available()) {
            return 'Simulasi tanpa pengiriman';
        }

        $policy = [];
        foreach (['minimum', 'order', 'deposit', 'fresh', 'cooldown'] as $key) {
            $value = config("telegram_ops.$key");
            if (is_bool($value) || ! filter_var($value, FILTER_VALIDATE_INT, ['options' => [
                'min_range' => 1, 'max_range' => $key === 'minimum' ? PHP_INT_MAX : 2147483647,
            ]])) {
                return 'Konfigurasi ambang atau durasi belum valid';
            }
            $policy[$key] = (int) $value;
        }
        if (! $preview && (! preg_match('/^[1-9]\d*:[\w-]+$/D', (string) config('telegram_ops.token'))
            || ! preg_match('/^-?[1-9]\d*$/D', (string) config('telegram_ops.chat')))) {
            return 'Konfigurasi Telegram belum valid';
        }

        $now = now()->timestamp;
        if (! $preview && $row->available > $now) {
            return 'Menunggu';
        }
        if ($retryFailed && ! $preview) {
            foreach ($state as $label => $incident) {
                if ($incident['attempts'] >= 3) {
                    $state[$label]['attempts'] = 0;
                }
            }
            $changed = $query->where('revision', $row->revision)->update([
                'revision' => $row->revision + 1, 'incidents' => json_encode($state),
            ]);

            return $changed ? 'Percobaan diatur ulang untuk pemeriksaan berikutnya' : 'Menunggu';
        }
        $signals = $this->signals->read($mode, $policy);
        $changes = [];
        foreach ($signals as $label => $active) {
            $prior = $state[$label] ?? ['open' => false, 'attempts' => 0, 'next' => 0];
            if ($active === null) {
                continue;
            }
            if ($active === $prior['open']) {
                $state[$label] = array_replace($prior, ['attempts' => 0]);
            } elseif ($prior['attempts'] < 3 && (! $active || $prior['next'] <= $now)) {
                $changes[$label] = ($active ? 'PERINGATAN' : 'PULIH').' | '.$label;
                $state[$label] = $prior;
                $state[$label]['attempts']++;
            }
        }
        $message = "SakuStok [$mode]\n".implode("\n", $changes);
        if ($preview) {
            return $changes ? $message : 'Tidak ada perubahan';
        }

        // Reserve attempts before network I/O. A concurrent or stale reader loses this update.
        $revision = $row->revision + 1;
        if (! (clone $query)->where('revision', $row->revision)->update([
            'revision' => $revision, 'checked_at' => now(), 'incidents' => json_encode($state),
            'available' => $changes ? now()->timestamp + 60 : 0,
        ])) {
            return 'Menunggu';
        }
        if (! $changes) {
            return 'Tidak ada perubahan';
        }

        [$result, $delay] = $this->transport->send($message);
        $update = ['result' => $result, 'available' => now()->timestamp + $delay];
        foreach ($changes as $label => $line) {
            if ($result === 'terkirim') {
                $update['sent_at'] = now();
                $state[$label] = ['open' => $signals[$label], 'attempts' => 0,
                    'next' => $now + $policy['cooldown'] * 60];
            } elseif (! $delay) {
                $state[$label]['attempts'] = 3;
            }
        }
        $query->where('revision', $revision)->update($update + ['incidents' => json_encode($state)]);

        return $result;
    }
}
