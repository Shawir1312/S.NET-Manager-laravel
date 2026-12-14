<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tabel yang disinkronkan dua arah antar server (VPS ⇄ server lokal). */
    private const TABLES = ['users', 'routers', 'profiles', 'splitters', 'odcs', 'odps', 'pppoe_customers', 'vouchers', 'sales_log', 'pppoe_payments', 'penagihan', 'voucher_claims'];

    /**
     * UUID global per baris: ID lokal boleh beda antar server, sinkron mencocokkan lewat sync_uuid.
     * Baris lama diberi UUID dari nama tabel + id, sehingga server lokal hasil salinan database VPS
     * mendapat UUID yang sama persis.
     */
    public function up(): void
    {
        Schema::table('sales_log', function (Blueprint $table) {
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable()->index();
        });
        DB::table('sales_log')->update(['created_at' => DB::raw('sold_at'), 'updated_at' => DB::raw('sold_at')]);

        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->uuid('sync_uuid')->nullable()->unique());
            DB::table($name)->orderBy('id')->select('id')->chunkById(500, function ($rows) use ($name) {
                foreach ($rows as $row) {
                    DB::table($name)->where('id', $row->id)->update(['sync_uuid' => self::uuidFor($name, $row->id)]);
                }
            });
        }

        Schema::create('sync_tombstones', function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 40);
            $table->uuid('sync_uuid');
            $table->timestamp('deleted_at')->index();
            $table->index(['table_name', 'sync_uuid']);
        });
    }

    public static function uuidFor(string $table, int $id): string
    {
        $h = md5("snet-sync:{$table}:{$id}");

        return sprintf('%s-%s-5%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 16, 4), substr($h, 20, 12));
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_tombstones');
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('sync_uuid'));
        }
        Schema::table('sales_log', fn (Blueprint $table) => $table->dropColumn(['created_at', 'updated_at']));
    }
};
