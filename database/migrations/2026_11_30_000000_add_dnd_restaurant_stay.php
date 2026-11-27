<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Guests and guest presets get how long they stay and extend their stay for, each between a lowest
     * and a highest, and the longest they can stay. Customers keep where they are in their visit while they are at the
     * restaurant. Guests so far stay an hour, for three at most.
     * Customers made from a random guest are temporary, and are deleted along with the guest
     */
    public function up(): void
    {
        foreach (['dnd__restaurant_guest', 'dnd__restaurant_guest_preset'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                // In minutes. The stay is picked between its lowest and highest when they arrive, and the extension when
                // they extend their stay
                $table->unsignedInteger('stay_min')->default(45)->after('manual_order');
                $table->unsignedInteger('stay_max')->default(75)->after('stay_min');
                $table->unsignedInteger('extension_min')->default(45)->after('stay_max');
                $table->unsignedInteger('extension_max')->default(75)->after('extension_min');
                $table->unsignedInteger('max_stay')->default(180)->after('extension_max');
            });
        }

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // The times, stage and meals of the visit the customer is on, or null when they aren't at the restaurant
            $table->json('visit')->nullable()->after('guest_order');
            // The random guest the customer arrived from, which makes them temporary
            $table->uuid('guest_uuid')->nullable()->after('visit');
            $table->foreign('guest_uuid')->references('uuid')->on('dnd__restaurant_guest')->onDelete('cascade')->onUpdate('no action');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        foreach (['dnd__restaurant_guest', 'dnd__restaurant_guest_preset'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['stay_min', 'stay_max', 'extension_min', 'extension_max', 'max_stay']);
            });
        }

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropForeign(['guest_uuid']);
            $table->dropColumn(['visit', 'guest_uuid']);
        });
    }
};
