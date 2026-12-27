<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Beberapa server lama otomatis menambahkan ON UPDATE pada TIMESTAMP pertama.
        // Keputusan admin harus mempertahankan waktu kedaluwarsa dalam bukti pengajuan.
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $auto = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', DB::getTablePrefix().'approval_requests')
            ->where('column_name', 'expires_at')->where('extra', 'like', '%on update%')->exists();
        if ($auto) {
            Schema::table('approval_requests', fn (Blueprint $table) => $table->timestamp('expires_at')->useCurrent()->change());
        }
    }

    public function down(): void
    {
        // Jangan pasang kembali efek samping server lama. Kolom tetap kompatibel dengan versi sebelumnya.
    }
};
