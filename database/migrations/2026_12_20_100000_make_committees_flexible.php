<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Flexible committees: every member has an own installment, the number of rounds is set by hand
 * (not tied to the number of members) and the committee can be given to a member in parts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('committees', function (Blueprint $table) {
            $table->unsignedSmallInteger('total_rounds')->nullable()->after('round_days');
        });
        Schema::table('committee_members', function (Blueprint $table) {
            $table->decimal('installment_amount', 12, 2)->nullable()->after('phone'); // per month or per day
        });
        Schema::create('committee_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_member_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('round')->nullable(); // round that was running, empty = before the first one
            $table->decimal('amount', 12, 2);
            $table->date('paid_on');
            $table->string('payment_method', 30);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Old committees: as many rounds as members, everyone with the committee's installment
        foreach (DB::table('committees')->get() as $committee) {
            DB::table('committees')->where('id', $committee->id)->update([
                'total_rounds' => DB::table('committee_members')->where('committee_id', $committee->id)->count(),
            ]);
            DB::table('committee_members')->where('committee_id', $committee->id)->update(['installment_amount' => $committee->installment_amount]);
        }
        foreach (DB::table('committee_members')->whereNotNull('paid_out_on')->get() as $member) {
            DB::table('committee_payouts')->insert([
                'committee_member_id' => $member->id,
                'round' => $member->turn,
                'amount' => $member->paid_out_amount,
                'paid_on' => $member->paid_out_on,
                'payment_method' => $member->paid_out_method ?: 'cash',
                'note' => $member->paid_out_note,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('committee_members', function (Blueprint $table) {
            $table->dropColumn(['paid_out_on', 'paid_out_amount', 'paid_out_method', 'paid_out_note']);
        });
    }

    public function down(): void
    {
        Schema::table('committee_members', function (Blueprint $table) {
            $table->date('paid_out_on')->nullable();
            $table->decimal('paid_out_amount', 12, 2)->nullable();
            $table->string('paid_out_method', 30)->nullable();
            $table->string('paid_out_note')->nullable();
        });
        // Several parts of one member become one total
        foreach (DB::table('committee_payouts')->orderBy('paid_on')->orderBy('id')->get()->groupBy('committee_member_id') as $memberId => $parts) {
            DB::table('committee_members')->where('id', $memberId)->update([
                'paid_out_on' => $parts->last()->paid_on,
                'paid_out_amount' => $parts->sum('amount'),
                'paid_out_method' => $parts->last()->payment_method,
                'paid_out_note' => $parts->last()->note,
            ]);
        }
        Schema::dropIfExists('committee_payouts');
        Schema::table('committee_members', fn (Blueprint $table) => $table->dropColumn('installment_amount'));
        Schema::table('committees', fn (Blueprint $table) => $table->dropColumn('total_rounds'));
    }
};
