<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('products', function (Blueprint $t) {
            $t->string('key', 48)->primary();
            $t->string('name');
            $t->enum('category', ['meal','spice','tool','essential']);
            $t->string('region');
            $t->string('unit');
            $t->text('copy');
            $t->decimal('price', 12, 2);
        });
        Schema::create('product_options', function (Blueprint $t) {
            $t->id();
            $t->string('product_key', 48);
            $t->string('label', 100);
            $t->decimal('price', 12, 2);
            $t->foreign('product_key')->references('key')->on('products')->cascadeOnDelete();
            $t->unique(['product_key', 'label']);
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->string('id', 48)->primary();
            $t->string('user_id', 48)->nullable();
            $t->foreign('user_id')->references('id')->on('users');
            $t->string('owner_key', 80);
            $t->uuid('request_id');
            $t->unique(['owner_key', 'request_id']);
            $t->date('date');
            $t->decimal('subtotal', 12, 2);
            $t->decimal('fee', 12, 2);
            $t->decimal('total', 12, 2);
            $t->text('contact'); // encrypted JSON
            $t->enum('fulfillment',['pickup','delivery']);
            $t->string('slot');
            $t->string('payment');
        });
        Schema::create('order_lines', function (Blueprint $t) {
            $t->id();
            $t->string('order_id', 48);
            $t->string('product_key', 48);
            $t->string('option', 100);
            $t->decimal('price', 12, 2);
            $t->unsignedSmallInteger('qty');
            $t->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $t->foreign('product_key')->references('key')->on('products');
            $t->unique(['order_id','product_key','option']);
        });
        Schema::create('transactions', function (Blueprint $t) {
            $t->string('id', 48)->primary();
            $t->date('date')->index();
            $t->enum('department', ['Kitchen', 'Catering', 'Store']);
            $t->enum('type', ['income', 'expense']);
            $t->enum('category', ['sales','ingredients','stock','overhead','other']);
            $t->string('description');
            $t->decimal('amount', 12, 2);
        });
        Schema::create('staff', function (Blueprint $t) {
            $t->string('id', 48)->primary();
            $t->string('user_id', 48)->nullable()->unique();
            $t->foreign('user_id')->references('id')->on('users');
            $t->string('name',120);
            $t->decimal('base',12,2);
        });
        Schema::create('events', function (Blueprint $t) {
            $t->string('id', 48)->primary();
            $t->string('name');
            $t->date('date')->index();
            $t->unsignedInteger('guests');
            $t->decimal('sales',12,2);
            $t->decimal('cost',12,2);
            $t->boolean('approved')->default(false);
        });
        Schema::create('event_allowances', function (Blueprint $t) {
            $t->string('event_id',48);
            $t->string('staff_id',48);
            $t->decimal('amount',12,2);
            $t->primary(['event_id','staff_id']);
            $t->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
            $t->foreign('staff_id')->references('id')->on('staff');
        });
        Schema::create('adjustments', function (Blueprint $t) {
            $t->string('id',48)->primary();
            $t->string('staff_id',48);
            $t->foreign('staff_id')->references('id')->on('staff');
            $t->char('month',7)->index();
            $t->enum('type',['allowance','deduction']);
            $t->string('reason');
            $t->decimal('amount',12,2);
        });
        Schema::create('invoices', function (Blueprint $t) {
            $t->string('id',48)->primary();
            $t->string('student_id',48);
            $t->foreign('student_id')->references('id')->on('users');
            $t->string('module');
            $t->decimal('amount',12,2);
            $t->date('due');
            $t->date('created');
        });
        Schema::create('payments', function (Blueprint $t) {
            $t->string('id',48)->primary();
            $t->string('invoice_id',48);
            $t->foreign('invoice_id')->references('id')->on('invoices');
            $t->uuid('request_id');
            $t->unique(['invoice_id','request_id']);
            $t->decimal('amount',12,2);
            $t->date('date');
            $t->string('method');
            $t->string('receipt_id',48)->unique();
        });
        Schema::create('product_performance', function (Blueprint $t) {
            $t->string('id',48)->primary();
            $t->char('month',7);
            $t->string('product_key',48);
            $t->foreign('product_key')->references('key')->on('products');
            $t->unsignedInteger('units');
            $t->decimal('unit_cost',12,2);
            $t->unique(['month','product_key']);
        });
        Schema::create('payroll_reports', function (Blueprint $t) {
            $t->string('id',48)->primary();
            $t->char('month',7)->index();
            $t->timestamp('created');
            $t->decimal('total',14,2);
            $t->json('rows');
        });
    }

    public function down(): void
    {
        foreach (['payroll_reports','product_performance','payments','invoices','adjustments','event_allowances',
            'events','staff','transactions','order_lines','orders','product_options','products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
