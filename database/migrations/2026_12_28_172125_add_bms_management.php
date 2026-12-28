<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE employers ADD COLUMN bms_tenant_id bigint UNIQUE;
CREATE TABLE payroll_profiles (
 employer_id bigint REFERENCES employers NOT NULL,
 employee_id bigint NOT NULL,
 revision integer NOT NULL,
 detail jsonb NOT NULL,
 updated_by bigint NOT NULL,
 updated_at timestamptz NOT NULL DEFAULT now(),
 PRIMARY KEY (employer_id, employee_id)
);
CREATE TABLE payroll_reviews (
 run_id uuid PRIMARY KEY REFERENCES payruns,
 employer_id bigint REFERENCES employers NOT NULL,
 actor bigint NOT NULL,
 fingerprint char(64) NOT NULL,
 detail jsonb NOT NULL,
 UNIQUE(employer_id, fingerprint)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE payroll_reviews, payroll_profiles; ALTER TABLE employers DROP COLUMN bms_tenant_id');
    }
};
