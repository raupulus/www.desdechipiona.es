<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Añade soporte de difusión automática (`auto_share`) en contenidos editoriales,
     * programación temporal (`published_at`) en refranes y la tabla centralizada
     * polimórfica `social_publications` para la cola y auditoría multicanal.
     */
    public function up(): void
    {
        // Interruptor de difusión en redes para noticias, páginas y artículos
        Schema::table('news', function (Blueprint $table): void {
            $table->boolean('auto_share')->default(true)->after('featured')
                ->comment('Indica si la noticia debe difundirse automáticamente en redes al publicarse');
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->boolean('auto_share')->default(true)->after('featured')
                ->comment('Indica si la página debe difundirse automáticamente en redes al publicarse');
        });

        Schema::table('posts', function (Blueprint $table): void {
            $table->boolean('auto_share')->default(true)->after('featured')
                ->comment('Indica si el artículo debe difundirse automáticamente en redes al publicarse');
        });

        // Programación temporal y difusión en redes para el refranero popular
        Schema::table('proverbs', function (Blueprint $table): void {
            $table->boolean('auto_share')->default(true)->after('featured')
                ->comment('Indica si el refrán debe difundirse automáticamente en redes al aprobarse');
            $table->timestamp('published_at')->nullable()->after('auto_share')->index()
                ->comment('Fecha y hora programada de visibilidad pública y difusión del refrán');
        });

        // Tabla centralizada polimórfica de cola e historial de difusión en redes sociales
        Schema::create('social_publications', function (Blueprint $table): void {
            $table->id();
            $table->morphs('publishable');
            $table->string('channel', 50)
                ->comment('Canal destino de difusión (ej. telegram, bluesky, mastodon)');
            $table->string('status', 30)->default('pending')->index()
                ->comment('Estado del envío (pending, processing, sent, failed, skipped)');
            $table->timestamp('scheduled_for')->nullable()->index()
                ->comment('Fecha/hora mínima a partir de la cual el envío es elegible');
            $table->timestamp('published_at')->nullable()->index()
                ->comment('Fecha/hora efectiva en la que se confirmó la publicación en la red');
            $table->string('external_id', 191)->nullable()
                ->comment('Identificador externo devuelto por la red (ej. message_id de Telegram)');
            $table->string('external_url', 512)->nullable()
                ->comment('Enlace directo a la publicación en la red social si es público');
            $table->unsignedSmallInteger('attempts')->default(0)
                ->comment('Número de intentos de publicación realizados');
            $table->timestamp('last_attempt_at')->nullable()
                ->comment('Fecha/hora del último intento de envío');
            $table->text('last_error')->nullable()
                ->comment('Último mensaje de error registrado en caso de fallo');
            $table->json('payload')->nullable()
                ->comment('Instantánea del contenido enviado o previsualizado (título, texto, enlace, imagen)');
            $table->timestamps();

            // Impide envíos duplicados del mismo contenido al mismo canal
            $table->unique(['publishable_type', 'publishable_id', 'channel'], 'social_pub_unique_morph_channel');
            // Acelera la consulta del motor de goteo (social:dispatch)
            $table->index(['channel', 'status', 'scheduled_for'], 'social_pub_dispatch_idx');
        });
    }

    /**
     * Revierte las tablas y columnas de difusión en redes y programación.
     */
    public function down(): void
    {
        Schema::dropIfExists('social_publications');

        Schema::table('proverbs', function (Blueprint $table): void {
            $table->dropIndex(['published_at']);
            $table->dropColumn(['auto_share', 'published_at']);
        });

        Schema::table('posts', function (Blueprint $table): void {
            $table->dropColumn('auto_share');
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn('auto_share');
        });

        Schema::table('news', function (Blueprint $table): void {
            $table->dropColumn('auto_share');
        });
    }
};
