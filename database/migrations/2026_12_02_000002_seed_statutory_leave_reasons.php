<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Initial reasons for Emergency Leave (Kanuni ya 59) and Leave Without Pay
     * (Kanuni ya 63). They are ordinary leave_reasons rows from here on: HR
     * edits, adds and deletes them from the Leave policies page when the
     * regulations change. Seeded only when the type exists and has no reasons
     * yet, so re-running or a hand-edited list is never overwritten.
     */
    public function up(): void
    {
        $sets = [
            'EMERGENCY' => [
                ['Kifo cha mume/mke', 'Miezi 4 na siku 10', 130, 'fixed'],
                ['Kifo cha mke (kwa mume)', 'Siku 7', 7, 'fixed'],
                ['Kifo cha baba/mama/mtoto/dada/kaka', 'Siku 3', 3, 'fixed'],
                ['Kifo cha baba/mama mkwe', 'Siku 3', 3, 'fixed'],
                ['Kwenda ibada ya Hija, Umra, Itikafu, Ijtimai na ibada nyingine', 'Kulingana na idhini (Waraka wa 1)', null, 'as_approved'],
                ['Kufunga ndoa', 'Kulingana na idhini (Waraka wa 1)', null, 'as_approved'],
                ['Kumpeleka mgonjwa hospitali (baba, mama, mtoto, mke/mume, mkwe, ndugu wa kigeni)', 'Hadi siku 5 kwa mwaka (Waraka wa 1)', 5, 'per_year'],
                ['Masomo wakiwa kazini (ruhusa ya kujifundisha na maandalizi ya mtihani)', 'Kulingana na idhini (Waraka wa 1)', null, 'as_approved'],
            ],
            'WITHOUT_PAY' => [
                ['Mtumishi kupata kazi katika Mashirika ya Kimataifa'],
                ['Mtumishi kumfuata mume/mke mbali na kituo chake cha kazi (kwa likizo au uhamisho)'],
                ['Mtumishi kujihusisha na siasa'],
                ['Mtumishi kuhudhuria maziko au maombolezo ya jamaa yake nje ya Zanzibar'],
                ['Mtumishi kumshughulikia mgonjwa (mwanawe, baba yake, mama yake au mtegemezi)'],
                ['Mtumishi kumfuata mume/mke aliyepata nafasi ya masomo nje ya nchi'],
                ['Mtumishi kuoa/kuolewa na mume/mke anayeishi nje ya Zanzibar'],
                ['Wake/waume wa Viongozi wa ngazi za juu (Rais na Makamu wa Rais) ambao ni watumishi wa umma'],
                ['Mtumishi kumfuata mume/mke aliyepewa uhamisho na Serikali au aliyeazimwa kwa kazi za nje ya nchi'],
            ],
        ];

        foreach ($sets as $typeCode => $rows) {
            $typeId = DB::table('leave_types')->where('code', $typeCode)->value('id');
            if (! $typeId || DB::table('leave_reasons')->where('leave_type_id', $typeId)->exists()) {
                continue;
            }

            foreach ($rows as $i => $row) {
                DB::table('leave_reasons')->insert([
                    'leave_type_id' => $typeId,
                    'code' => $typeCode.'-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    'name' => $row[0],
                    'description' => $row[1] ?? 'Muda: mwezi 1 hadi miaka 3 (unaweza kuongezwa kipindi cha pili)',
                    'maximum_days' => $row[2] ?? null,
                    'period_type' => $row[3] ?? 'as_approved',
                    'requires_document' => false,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('leave_reasons')
            ->where(function ($q) {
                $q->where('code', 'like', 'EMERGENCY-%')->orWhere('code', 'like', 'WITHOUT_PAY-%');
            })
            ->delete();
    }
};
