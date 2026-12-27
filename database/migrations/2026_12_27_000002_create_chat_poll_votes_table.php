<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chat_poll_votes')) {
            Schema::create('chat_poll_votes', function (Blueprint $table) {
                $table->id();
                $table->string('chat_message_id', 100);
                $table->string('voter_email', 191);
                $table->unsignedTinyInteger('option_index');
                $table->timestamps();

                $table->unique(['chat_message_id', 'voter_email']);
                $table->foreign('chat_message_id')->references('id')->on('chat_messages')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_poll_votes');
    }
};
