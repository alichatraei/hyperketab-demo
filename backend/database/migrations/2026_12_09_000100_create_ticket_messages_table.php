<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Support tickets become conversations («تیکت‌های پشتیبانی» in the app and in both panels):
// - tickets gain a category, a priority, an optional order or book, the staff member it is assigned to and the time of
//   its last message; status adds «waiting» (waiting for the customer) and becomes a plain string;
// - every message (customer or staff, with an optional image/PDF on the private disk) is a ticket_messages row.
// The old one-shot tickets keep their text: body → the customer's first message, answer → a staff reply.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $t->string('author', 10);                                   // customer | staff
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // the staff member who wrote it
            $t->text('body')->nullable();                               // empty when only a file was sent
            $t->string('attachment_path')->nullable();                  // private disk: tickets/{ticket}/{ulid}.{ext}
            $t->string('attachment_name', 160)->nullable();
            $t->string('attachment_mime', 60)->nullable();
            $t->unsignedInteger('attachment_size')->nullable();
            // staff reply: when the customer opened it; customer message: when staff opened the ticket after it
            $t->timestamp('read_at')->nullable();
            // staff replies only: the push (pending → sent | none | failed) and the optional SMS (pending → sent | failed)
            $t->string('notify_status', 10)->nullable()->index();
            $t->string('sms_status', 10)->nullable()->index();
            $t->timestamps();
            $t->index(['ticket_id', 'author', 'read_at']);
        });

        Schema::table('tickets', function (Blueprint $t) {
            $t->string('category', 20)->default('other')->after('subject');
            $t->string('priority', 10)->default('normal')->after('category');
            $t->foreignId('order_id')->nullable()->after('priority')->constrained()->nullOnDelete();
            $t->foreignId('book_id')->nullable()->after('order_id')->constrained()->nullOnDelete();
            $t->foreignId('assigned_to')->nullable()->after('book_id')->constrained('users')->nullOnDelete();
            $t->timestamp('last_message_at')->nullable()->after('answer');
            $t->timestamp('closed_at')->nullable()->after('last_message_at');
        });
        Schema::table('tickets', function (Blueprint $t) {
            // open (waiting for staff) | answered | waiting (for the customer) | closed
            $t->string('status', 20)->default('open')->change();
            $t->index(['status', 'last_message_at']);
            $t->index(['customer_id', 'last_message_at']);
        });

        DB::table('tickets')->orderBy('id')->each(function (object $ticket) {
            $rows = [[
                'ticket_id' => $ticket->id, 'author' => 'customer', 'body' => $ticket->body,
                'read_at' => filled($ticket->answer) ? $ticket->updated_at : null,
                'created_at' => $ticket->created_at, 'updated_at' => $ticket->created_at,
            ]];
            if (filled($ticket->answer)) {
                // already answered in the old panel: the customer saw it there (no push for history)
                $rows[] = [
                    'ticket_id' => $ticket->id, 'author' => 'staff', 'body' => $ticket->answer, 'read_at' => $ticket->updated_at,
                    'created_at' => $ticket->updated_at, 'updated_at' => $ticket->updated_at,
                ];
            }
            DB::table('ticket_messages')->insert($rows);
            DB::table('tickets')->where('id', $ticket->id)->update([
                'last_message_at' => $ticket->updated_at ?? $ticket->created_at,
                'closed_at' => $ticket->status === 'closed' ? $ticket->updated_at : null,
            ]);
        });

        Schema::table('tickets', function (Blueprint $t) {
            $t->dropColumn(['body', 'answer']);
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $t) {
            $t->text('body')->nullable();
            $t->text('answer')->nullable();
        });
        foreach (DB::table('tickets')->pluck('id') as $id) {
            $first = DB::table('ticket_messages')->where('ticket_id', $id)->where('author', 'customer')->orderBy('id')->value('body');
            $answer = DB::table('ticket_messages')->where('ticket_id', $id)->where('author', 'staff')->orderByDesc('id')->value('body');
            DB::table('tickets')->where('id', $id)->update(['body' => (string) $first, 'answer' => $answer]);
        }
        DB::table('tickets')->where('status', 'waiting')->update(['status' => 'answered']);

        Schema::table('tickets', function (Blueprint $t) {
            $t->dropIndex(['status', 'last_message_at']);
            $t->dropIndex(['customer_id', 'last_message_at']);
            $t->dropConstrainedForeignId('order_id');
            $t->dropConstrainedForeignId('book_id');
            $t->dropConstrainedForeignId('assigned_to');
            $t->dropColumn(['category', 'priority', 'last_message_at', 'closed_at']);
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->enum('status', ['open', 'answered', 'closed'])->default('open')->change();
        });
        Schema::dropIfExists('ticket_messages');
    }
};
