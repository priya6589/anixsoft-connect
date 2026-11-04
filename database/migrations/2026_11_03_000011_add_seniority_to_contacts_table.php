<?php

use App\Models\Contact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Seniority read from the LinkedIn position (owner, executive, director, manager),
     * for the "decision makers" filter. Filled in here for contacts already imported.
     */
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('seniority', 20)->nullable()->after('position')->index();
        });

        DB::table('contacts')->select('id', 'position')->whereNotNull('position')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    if ($seniority = Contact::seniorityFor($row->position)) {
                        DB::table('contacts')->where('id', $row->id)->update(['seniority' => $seniority]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['seniority']);
            $table->dropColumn('seniority');
        });
    }
};
