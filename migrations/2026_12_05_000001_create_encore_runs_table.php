<?php

declare(strict_types=1);

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// One row per slot a schedule posted (or tried to). The unique (schedule_id, slot_key) is the
// claim: a slot is inserted once, before its discussion is started, so two overlapping runs or a
// restart mid-run can never post it twice.
return Migration::createTable('encore_runs', function (Blueprint $table): void {
    $table->increments('id');
    $table->unsignedInteger('schedule_id');
    // "2026-12-05 09:00" (UTC) for a scheduled slot, "manual 2026-12-05 09:03" for Post now.
    $table->string('slot_key', 40);
    $table->dateTime('slot_at');
    // The discussion title, as rendered for this slot.
    $table->string('title', 200);
    // pending, posted, failed
    $table->string('status', 16);
    $table->unsignedInteger('discussion_id')->nullable();
    $table->string('message', 500)->nullable();
    $table->unsignedInteger('missed')->default(0);
    $table->dateTime('created_at')->index();

    // The scheduler's every-minute look for claims cut off mid-run.
    $table->index(['status', 'created_at']);
    $table->unique(['schedule_id', 'slot_key']);
    $table->foreign('schedule_id')->references('id')->on('encore_schedules')->cascadeOnDelete();
    $table->foreign('discussion_id')->references('id')->on('discussions')->nullOnDelete();
});
