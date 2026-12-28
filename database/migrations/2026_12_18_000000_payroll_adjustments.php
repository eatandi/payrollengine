<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE regulations ADD COLUMN profile text NOT NULL DEFAULT 'manual',
 ADD COLUMN frequency text NOT NULL DEFAULT 'period';
CREATE TABLE payroll_adjustments (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 run_id uuid NOT NULL,
 employee text NOT NULL,
 reason text NOT NULL,
 digest char(64) UNIQUE NOT NULL,
 corrected jsonb NOT NULL,
 delta jsonb NOT NULL,
 paid_in uuid REFERENCES payruns,
 created_at timestamptz DEFAULT now() NOT NULL,
 FOREIGN KEY (run_id, employee) REFERENCES payslips
);
CREATE INDEX adjustment_history ON payroll_adjustments(run_id, employee, id DESC);
CREATE INDEX outstanding_adjustments ON payroll_adjustments(run_id) WHERE paid_in IS NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE payroll_adjustments; ALTER TABLE regulations DROP COLUMN profile, DROP COLUMN frequency;');
    }
};
