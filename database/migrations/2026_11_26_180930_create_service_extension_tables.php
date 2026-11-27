<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id'], 'order_items_id_tenant_unique');
        });

        Schema::create('service_zones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'slug'], 'service_zones_scope_slug_unique');
            $table->unique(['id', 'tenant_id'], 'service_zones_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'service_zones_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('dining_tables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('zone_id');
            $table->unsignedBigInteger('current_order_id')->nullable();
            $table->string('name', 80);
            $table->string('code', 40);
            $table->unsignedSmallInteger('capacity')->default(1);
            $table->decimal('position_x', 8, 2)->nullable();
            $table->decimal('position_y', 8, 2)->nullable();
            $table->string('shape', 20)->default('rect');
            $table->string('status', 24)->default('free');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'code'], 'dining_tables_scope_code_unique');
            $table->unique(['id', 'tenant_id'], 'dining_tables_id_tenant_unique');
            $table->index(['tenant_id', 'establishment_id', 'status'], 'dining_tables_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'dining_tables_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['zone_id', 'tenant_id'], 'dining_tables_zone_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('service_zones')
                ->restrictOnDelete();
            $table->foreign(['current_order_id', 'tenant_id'], 'dining_tables_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
        });

        Schema::create('table_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('name', 80);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'name'], 'table_groups_scope_name_unique');
            $table->unique(['id', 'tenant_id'], 'table_groups_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'table_groups_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('table_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('dining_table_id');
            $table->unsignedBigInteger('table_group_id')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('released_at')->nullable();
            $table->foreignId('moved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 160)->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'table_assignments_id_tenant_unique');
            $table->index(['tenant_id', 'order_id'], 'table_assignments_tenant_order_idx');
            $table->foreign(['order_id', 'tenant_id'], 'table_assignments_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
            $table->foreign(['dining_table_id', 'tenant_id'], 'table_assignments_table_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('dining_tables')
                ->restrictOnDelete();
            $table->foreign(['table_group_id', 'tenant_id'], 'table_assignments_group_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('table_groups')
                ->restrictOnDelete();
        });

        Schema::create('order_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'order_status_history_id_tenant_unique');
            $table->index(['tenant_id', 'order_id', 'changed_at'], 'order_status_history_lookup_idx');
            $table->foreign(['order_id', 'tenant_id'], 'order_status_history_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
        });

        Schema::create('preparation_stations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('kind', 20)->default('kitchen');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'code'], 'preparation_stations_scope_code_unique');
            $table->unique(['id', 'tenant_id'], 'preparation_stations_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'preparation_stations_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('product_stations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('station_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id', 'station_id'], 'product_stations_scope_unique');
            $table->unique(['id', 'tenant_id'], 'product_stations_id_tenant_unique');
            $table->foreign(['product_id', 'tenant_id'], 'product_stations_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign(['station_id', 'tenant_id'], 'product_stations_station_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('preparation_stations')
                ->restrictOnDelete();
        });

        Schema::create('station_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('station_id');
            $table->string('number', 40);
            $table->string('status', 20)->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('handed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'station_id', 'number'], 'station_tickets_scope_number_unique');
            $table->unique(['id', 'tenant_id'], 'station_tickets_id_tenant_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'station_tickets_queue_idx');
            $table->foreign(['order_id', 'tenant_id'], 'station_tickets_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
            $table->foreign(['station_id', 'tenant_id'], 'station_tickets_station_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('preparation_stations')
                ->restrictOnDelete();
        });

        Schema::create('station_ticket_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('station_ticket_id');
            $table->unsignedBigInteger('order_item_id');
            $table->decimal('quantity', 12, 3)->unsigned();
            $table->string('status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'station_ticket_id', 'order_item_id'], 'station_ticket_items_scope_unique');
            $table->unique(['id', 'tenant_id'], 'station_ticket_items_id_tenant_unique');
            $table->foreign(['station_ticket_id', 'tenant_id'], 'station_ticket_items_ticket_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('station_tickets')
                ->restrictOnDelete();
            $table->foreign(['order_item_id', 'tenant_id'], 'station_ticket_items_order_item_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('order_items')
                ->restrictOnDelete();
        });

        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('type', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'type', 'year'], 'document_sequences_scope_unique');
            $table->unique(['id', 'tenant_id'], 'document_sequences_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'document_sequences_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('type', 40);
            $table->string('number', 60);
            $table->string('status', 20)->default('draft');
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'type', 'number'], 'documents_scope_number_unique');
            $table->unique(['id', 'tenant_id'], 'documents_id_tenant_unique');
            $table->index(['tenant_id', 'created_at'], 'documents_tenant_created_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'documents_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('document_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('document_id');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'document_status_history_id_tenant_unique');
            $table->index(['tenant_id', 'document_id', 'changed_at'], 'document_status_history_lookup_idx');
            $table->foreign(['document_id', 'tenant_id'], 'document_status_history_document_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('documents')
                ->restrictOnDelete();
        });

        Schema::create('printers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('station_id')->nullable();
            $table->string('name', 120);
            $table->string('driver', 40)->default('escpos');
            $table->string('connection', 120)->nullable();
            $table->string('paper_size', 10)->default('80mm');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'name'], 'printers_scope_name_unique');
            $table->unique(['id', 'tenant_id'], 'printers_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'printers_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['station_id', 'tenant_id'], 'printers_station_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('preparation_stations')
                ->restrictOnDelete();
        });

        Schema::create('print_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('printer_id');
            $table->unsignedBigInteger('document_id');
            $table->string('status', 20)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'print_jobs_id_tenant_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'print_jobs_queue_idx');
            $table->foreign(['printer_id', 'tenant_id'], 'print_jobs_printer_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('printers')
                ->restrictOnDelete();
            $table->foreign(['document_id', 'tenant_id'], 'print_jobs_document_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('documents')
                ->restrictOnDelete();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 60);
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'notifications_id_tenant_unique');
            $table->index(['tenant_id', 'user_id', 'read_at'], 'notifications_user_inbox_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'notifications_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 60);
            $table->string('channel', 20)->default('in_app');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'type', 'channel'], 'notification_preferences_scope_unique');
            $table->unique(['id', 'tenant_id'], 'notification_preferences_id_tenant_unique');
        });

        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('amount_minor');
            $table->string('allocation_type', 20)->default('item');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'payment_allocations_id_tenant_unique');
            $table->index(['tenant_id', 'sale_id'], 'payment_allocations_tenant_sale_idx');
            $table->foreign(['sale_id', 'tenant_id'], 'payment_allocations_sale_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('sales')
                ->restrictOnDelete();
            $table->foreign(['payment_id', 'tenant_id'], 'payment_allocations_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('printers');
        Schema::dropIfExists('document_status_history');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('station_ticket_items');
        Schema::dropIfExists('station_tickets');
        Schema::dropIfExists('product_stations');
        Schema::dropIfExists('preparation_stations');
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('table_assignments');
        Schema::dropIfExists('table_groups');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('service_zones');

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropUnique('order_items_id_tenant_unique');
        });
    }
};
