<details class="rounded-xl border bg-white p-4">
    <summary class="cursor-pointer font-bold">cURL (Bash dan Python 3)</summary>
    <pre class="mt-3 overflow-x-auto rounded-xl bg-slate-900 p-4 text-sm leading-6 text-teal-100"><code>set -eu
export ts=$(date +%s)
export body='{"ref_id":"ORDER-001","sku":"TEST-SUCCESS","destination":"0012345"}'
sig=$(python3 -c 'import hmac,os
env = os.environ
print(hmac.digest(env["SAKUSTOK_SECRET"].encode(),
    (env["ts"]+"."+env["body"]).encode(), "sha256").hex())')
printf '%s\n' "X-API-Key: $SAKUSTOK_API_KEY" "X-Timestamp: $ts" "X-Signature: $sig" |
  curl -sS -H @- -H 'Content-Type: application/json' \
    --data-binary "$body" '{{ url('/api/v1/transactions') }}'</code></pre>
</details>
<details class="rounded-xl border bg-white p-4">
    <summary class="cursor-pointer font-bold">Node.js 18+ (modul ES)</summary>
    <pre class="mt-3 overflow-x-auto rounded-xl bg-slate-900 p-4 text-sm leading-6 text-teal-100"><code>import { createHmac } from 'node:crypto';
const time = String(Math.floor(Date.now() / 1000));
const body = JSON.stringify({ref_id:'ORDER-001', sku:'TEST-SUCCESS', destination:'0012345'});
const signature = createHmac('sha256', process.env.SAKUSTOK_SECRET)
    .update(time + '.' + body).digest('hex');
const response = await fetch('{{ url('/api/v1/transactions') }}', {
    method:'POST', body, redirect:'error',
    headers: {
        'Content-Type':'application/json',
        'X-API-Key':process.env.SAKUSTOK_API_KEY,
        'X-Timestamp':time, 'X-Signature':signature
    }
});
console.log(await response.json());</code></pre>
</details>
<details class="rounded-xl border bg-white p-4">
    <summary class="cursor-pointer font-bold">Python 3 (requests)</summary>
    <pre class="mt-3 overflow-x-auto rounded-xl bg-slate-900 p-4 text-sm leading-6 text-teal-100"><code>import hmac, json, os, time, requests
ts = str(int(time.time()))
body = json.dumps({"ref_id":"ORDER-001", "sku":"TEST-SUCCESS", "destination":"0012345"}).encode()
secret = os.environ["SAKUSTOK_SECRET"].encode()
signature = hmac.digest(secret, ts.encode() + b"." + body, "sha256").hex()
response = requests.post("{{ url('/api/v1/transactions') }}", data=body, headers={
    "Content-Type": "application/json",
    "X-API-Key": os.environ["SAKUSTOK_API_KEY"],
    "X-Timestamp": ts, "X-Signature": signature
}, timeout=10, allow_redirects=False)
print(response.json())</code></pre>
</details>
