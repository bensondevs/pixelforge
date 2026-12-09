<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one flag that decides who may see everybody's money.
 *
 * `is_admin` lives on the users table rather than in a roles table because this brief has exactly one
 * privilege - the spend report - and a pivot for a single boolean would only add a join to the check
 * that guards a bill. It defaults to false and is written by nobody but an operator with a database
 * session: the model deliberately does not list it as fillable, so no request body can promote the
 * account that sent it.
 *
 * It also stays out of every user-facing payload by being read only through `User::isAdmin()` and the
 * `admin` gate, which is the difference between a flag and a permission.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->boolean('is_admin')->default(false)->after('password');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->dropColumn('is_admin');
        });
    }
};
