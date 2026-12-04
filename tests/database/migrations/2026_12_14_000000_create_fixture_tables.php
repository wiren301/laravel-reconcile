<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('nickname')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('phone')->nullable();
            $table->boolean('vip')->default(false);
            $table->string('status')->nullable();
            $table->date('born_on')->nullable();
            $table->json('settings')->nullable();
            $table->string('secret')->nullable();
            $table->text('private_note')->nullable();
            $table->unsignedBigInteger('merged_into_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->string('status');
            $table->boolean('archived')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('customer_tag', function (Blueprint $table) {
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('tag_id')->constrained();
            $table->string('role')->nullable();
            $table->unique(['customer_id', 'tag_id']);
        });

        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->string('line_1');
            $table->string('city');
            $table->unique(['customer_id', 'line_1']);
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained();
            $table->text('bio')->nullable();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->morphs('commentable');
            $table->string('body');
        });

        Schema::create('avatars', function (Blueprint $table) {
            $table->id();
            $table->morphs('avatarable');
            $table->string('path');
        });

        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('labelables', function (Blueprint $table) {
            $table->foreignId('label_id')->constrained();
            $table->morphs('labelable');
            $table->unique(['label_id', 'labelable_type', 'labelable_id']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained();
        });

        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('email')->nullable();
            $table->string('region');
            $table->unsignedBigInteger('merged_into_id')->nullable();
            $table->unique(['email', 'region']);
        });

        Schema::create('vendor_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('name');
        });

        Schema::create('vendor_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('vendor_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->restrictOnDelete();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->string('name');
            $table->string('merged_into_id')->nullable();
        });

        Schema::create('account_entries', function (Blueprint $table) {
            $table->id();
            $table->string('account_code');
            $table->foreign('account_code')->references('code')->on('accounts');
            $table->integer('amount');
        });

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('region')->nullable();
            // Before the foreign keys: PostgreSQL wants the index a key points at to be there first.
            $table->unique(['code']);
            $table->unique(['id', 'region']);
            $table->foreignId('referrer_id')->nullable()->constrained('members');
            $table->string('sponsor_code')->nullable();
            $table->foreign('sponsor_code')->references('code')->on('members');
            $table->foreignId('merged_into_id')->nullable()->constrained('members');
        });

        Schema::create('member_links', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained();
            $table->foreignId('friend_id')->constrained('members');
            $table->primary(['member_id', 'friend_id']);
        });

        Schema::create('member_ranks', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained();
            $table->foreignId('tag_id')->constrained();
            $table->integer('position');
            $table->primary(['member_id', 'position']);
        });

        Schema::create('member_badges', function (Blueprint $table) {
            $table->id();
            $table->string('member_code')->nullable();
            $table->foreign('member_code')->references('code')->on('members');
        });

        Schema::create('member_seats', function (Blueprint $table) {
            $table->id();
            $table->string('region')->nullable();
            $table->foreignId('member_id')->nullable();
            $table->foreign(['region', 'member_id'])->references(['region', 'id'])->on('members');
        });

        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('home_id')->constrained('members');
            $table->foreignId('away_id')->constrained('members');
            $table->date('played_on');
            $table->unique(['home_id', 'away_id', 'played_on']);
        });

        Schema::create('topics', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('merged_into_id')->nullable();
        });

        foreach (['posts', 'videos'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('title');
            });
        }

        Schema::create('topicables', function (Blueprint $table) {
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();
            $table->nullableMorphs('topicable');
            $table->unique(['topic_id', 'topicable_type', 'topicable_id']);
        });
    }
};
