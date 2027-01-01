# SakuStok H2H · Diagram sistem

[Beranda](../README.md) · [PRD](PRD.md)

## Arsitektur sistem

Permintaan dari [panel](../routes/web.php) dan [API](../routes/api.php) masuk ke [layanan transaksi](../app/Services/TransactionService.php). [Penjadwal](../routes/console.php) memeriksa status tertunda dan masa berlaku deposit.

```mermaid
flowchart TD
    Web[Panel Blade dan Alpine] --> Orders[Layanan transaksi]
    Api[API reseller] --> Orders
    Orders --> DB[(Transaksi dan mutasi)]
    Orders --> Queue[Antrean transaksi]
    Queue --> Proc[Pemroses pesanan]
    Cron[Penjadwal] --> Proc
    Proc <--> Digital[Layanan digital]
    Proc --> DB
    Proc --> Hook[Notifikasi webhook]
```

## Alur pengguna

Contoh pesanan prabayar dengan saldo cukup. Reseller mengirim referensi, memantau status, lalu mencocokkan hasil dengan mutasi. Mengirim ulang pemberitahuan tidak sama dengan memesan lagi.

```mermaid
flowchart TD
    Product[Pilih SKU dan tujuan] --> Check{Referensi sudah ada?}
    Check -->|Ya| Old[Cek transaksi terdahulu]
    Check -->|Tidak| Debit[Catat pesanan dan debit saldo]
    Debit --> Process[Proses pesanan]
    Process --> State{Hasil}
    State -->|Belum pasti| Pending[Tetap tertunda dan cek ulang]
    State -->|Berhasil| Success[Tampilkan hasil]
    State -->|Gagal final| Refund[Catat pengembalian saldo]
    Refund --> History[Periksa mutasi]
    Success --> History
```

## ERD inti

Diagram ini hanya menampilkan tabel, kolom dan relasi inti. Tabel lainnya tidak digambar.

```mermaid
erDiagram
    users ||--o| balances : memiliki
    users ||--o{ balance_mutations : mencatat
    users ||--o{ transactions : memesan
    products ||--o{ transactions : dipilih
    transactions ||--o{ transaction_attempts : diproses
    transactions ||--o{ webhook_deliveries : diberitahukan
    transactions {
        bigint id PK
        bigint user_id FK
        bigint product_id FK
        string ref_id
        string status
    }
    balances {
        bigint user_id FK, UK
        bigint amount
    }
    balance_mutations {
        bigint user_id FK
        bigint amount
        bigint balance_after
    }
    transaction_attempts {
        bigint transaction_id FK
    }
    webhook_deliveries {
        bigint transaction_id FK
        string event_id
        int attempt
    }
```

Pasangan `user_id` dan `ref_id` unik untuk setiap transaksi. Saldo dan mutasi terhubung ke pengguna, bukan melalui `balance_id`. Pada webhook, kombinasi `transaction_id`, `event_id` dan `attempt` unik, karena satu transaksi dapat mengirim lebih dari satu event. Sumber: migrasi [transaksi dan saldo](../database/migrations/2026_12_18_000003_create_h2h_tables.php), [operasional](../database/migrations/2026_12_18_000004_create_h2h_operations.php), dan [event webhook](../database/migrations/2026_12_25_000001_create_supplier_evidence_and_approvals.php).
