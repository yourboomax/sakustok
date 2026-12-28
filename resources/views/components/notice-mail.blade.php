@props(['title'])
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · SakuStok</title>
</head>
<body style="margin:0;background:#f1f5f9;padding:24px 12px;font:16px/1.6 Arial,sans-serif;color:#1e293b">
    <main style="max-width:520px;margin:auto;padding:26px;background:white;border-radius:18px;border:1px solid #e2e8f0">
        <strong style="color:#4338ca;letter-spacing:1px">SakuStok H2H</strong>
        <h1 style="font-size:23px;line-height:1.3;margin:20px 0">{{ $title }}</h1>
        {{ $slot }}
        <p style="border-top:1px solid #e2e8f0;margin-top:24px;padding-top:16px;font-size:13px;color:#64748b">Pesan otomatis dari SakuStok. Alamat ini tidak menerima balasan.</p>
    </main>
</body>
</html>
