<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE employers (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 name text UNIQUE NOT NULL,
 currency char(3) NOT NULL,
 token_hash char(64) UNIQUE NOT NULL
);
CREATE TABLE regulations (
 employer_id bigint REFERENCES employers NOT NULL,
 effective date NOT NULL,
 overtime_bps integer NOT NULL CHECK (overtime_bps BETWEEN 0 AND 100000),
 PRIMARY KEY (employer_id,effective)
);
CREATE TABLE payruns (
 id uuid PRIMARY KEY,
 employer_id bigint REFERENCES employers NOT NULL,
 starts date NOT NULL,
 ends date NOT NULL CHECK (ends >= starts),
 snapshot jsonb NOT NULL,
 created_at timestamptz DEFAULT now() NOT NULL,
 UNIQUE (employer_id,starts,ends)
);
CREATE TABLE payslips (
 run_id uuid REFERENCES payruns NOT NULL,
 employee text NOT NULL,
 detail jsonb NOT NULL,
 PRIMARY KEY (run_id,employee)
);
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE payslips, payruns, regulations, employers');
    }
};
