<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was put in front of a student or applicant on WhatsApp, by whom and
 * when: so a colleague sees that somebody already reminded this student.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_messages')) {
            return;
        }
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);                 // receipt | reminder | answer-fee | answer-installment | answer-multi
            $table->unsignedBigInteger('subject_id');   // the fee, the student or the receipt it is about
            $table->unsignedBigInteger('student_id')->nullable()->index();
            $table->unsignedBigInteger('application_id')->nullable()->index();
            $table->string('number', 20);
            $table->text('body');
            $table->string('status', 20)->default('opened');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['kind', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
