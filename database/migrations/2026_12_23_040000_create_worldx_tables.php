<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worldx_jobs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('kind', 12);
            $table->string('world');
            $table->string('status', 10);
            $table->string('step', 10);
            $table->json('steps');
            $table->unsignedTinyInteger('percent');
            $table->unsignedInteger('tick');
            $table->longText('data');
            $table->string('note', 40)->nullable();
            $table->string('detail')->nullable();
            $table->boolean('cancel');
            $table->timestamps();
            $table->timestamp('finished_at')->nullable();
            $table->index(['server_id', 'status']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // What was taken away or changed, and lies in .worlds/<job> on the server until it is brought back or its time is over.
        Schema::create('worldx_kept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->string('kind', 12);
            $table->string('world');
            $table->string('part')->nullable();
            $table->string('folder', 40);
            $table->longText('items');
            $table->string('user_name');
            $table->timestamp('created_at');
            $table->index(['server_id', 'created_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        // What was read out of the region files, for the map.
        Schema::create('worldx_regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->string('world', 120);
            $table->string('dimension', 120);
            $table->integer('x');
            $table->integer('z');
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('changed');
            $table->unsignedSmallInteger('chunks');
            $table->unsignedSmallInteger('unsure');
            $table->unsignedBigInteger('longest');
            $table->binary('picture')->nullable();
            $table->unique(['server_id', 'world', 'dimension', 'x', 'z'], 'worldx_regions_place');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worldx_regions');
        Schema::dropIfExists('worldx_kept');
        Schema::dropIfExists('worldx_jobs');
    }
};
