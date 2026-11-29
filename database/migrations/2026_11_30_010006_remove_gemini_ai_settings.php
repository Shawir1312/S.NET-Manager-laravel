<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Asisten AI kini hanya memakai Groq: buang key & pengaturan Gemini yang tersimpan. */
    public function up(): void
    {
        DB::table('pppoe_settings')->whereIn('setting_key', ['ai_gemini_key', 'ai_model', 'ai_provider'])->delete();
    }

    public function down(): void {}
};
