<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DATABASE_TIMESTAMPS = ['admin_orders', 'admin_order_status_changes', 'order_payment_events', 'order_payment_proof_files'];

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (self::DATABASE_TIMESTAMPS as $name) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dateTime('created_at')->change();
                });

                // The old database defaults wrote the real instant in the MySQL session timezone.
                DB::table($name)->update([
                    'created_at' => DB::raw("TIMESTAMPADD(SECOND, UNIX_TIMESTAMP(created_at), '1970-01-01 00:00:00')"),
                ]);
            }

            // These columns already contain UTC wall-clock values supplied by the application.
            foreach (['order_payment_attempts', 'order_payment_refunds'] as $name) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dateTime('created_at')->nullable()->change();
                    $table->dateTime('updated_at')->nullable()->change();
                });
            }
            Schema::table('order_payment_attempts', function (Blueprint $table): void {
                $table->dateTime('proof_verified_at')->nullable()->change();
            });
        }

        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dateTime('confirmed_at')->nullable();
            $table->string('confirmation_time_source', 16)->nullable();
        });
        Schema::table('order_payment_events', function (Blueprint $table): void {
            $table->dateTime('occurred_at')->nullable();
        });

        DB::table('order_payment_attempts')->where('mode', 'offline')->where('status', 'paid')->update([
            'confirmed_at' => DB::raw('created_at'),
            'confirmation_time_source' => 'recorded',
        ]);
        DB::table('order_payment_attempts')->where('mode', 'online')->whereIn('status', ['paid', 'partially_refunded', 'refunded'])
            ->whereExists(fn ($events) => $events->from('order_payment_events')
                ->whereColumn('payment_attempt_id', 'order_payment_attempts.id')->where('status', 'paid')->where('applied', true))
            ->update([
                'confirmed_at' => DB::raw("(SELECT MIN(events.created_at) FROM order_payment_events AS events WHERE events.payment_attempt_id = order_payment_attempts.id AND events.status = 'paid' AND events.applied = 1)"),
                'confirmation_time_source' => 'recorded',
            ]);
    }

    public function down(): void
    {
        Schema::table('order_payment_events', function (Blueprint $table): void {
            $table->dropColumn('occurred_at');
        });
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropColumn(['confirmed_at', 'confirmation_time_source']);
        });

        if (DB::getDriverName() === 'mysql') {
            foreach (self::DATABASE_TIMESTAMPS as $name) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->timestamp('created_at')->useCurrent()->change();
                });
            }
            foreach (['order_payment_attempts', 'order_payment_refunds'] as $name) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->timestamp('created_at')->nullable()->change();
                    $table->timestamp('updated_at')->nullable()->change();
                });
            }
            Schema::table('order_payment_attempts', function (Blueprint $table): void {
                $table->timestamp('proof_verified_at')->nullable()->change();
            });
        }
    }
};
