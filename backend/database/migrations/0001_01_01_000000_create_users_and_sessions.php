<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->string('id', 48)->primary();
            $t->string('username', 64)->unique();
            $t->string('name', 120);
            $t->string('email')->unique();
            $t->string('password');
            $t->enum('role', ['admin', 'accounting', 'student', 'chef'])->default('student');
            $t->boolean('active')->default(true);
            $t->mediumText('picture')->nullable();
            $t->text('card')->nullable(); // Laravel encrypted cast, demo last four only
            $t->json('preferences');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_id', 48)->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
