<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    public function run(): void
    {
        $s = [
            ['key' => 'site_title', 'display_name' => 'Título del sitio', 'value' => 'Desde Chipiona', 'type' => 'text', 'group' => 'general', 'order' => 1],
            ['key' => 'site_description', 'display_name' => 'Descripción del sitio', 'value' => 'Portal documental, histórico, natural y cultural sobre Chipiona (Cádiz). Investigación personal e iniciativa privada de Raúl Caro Pastorino.', 'type' => 'textarea', 'group' => 'general', 'order' => 2],
            ['key' => 'contact_email', 'display_name' => 'Email de contacto', 'value' => 'info@desdechipiona.es', 'type' => 'text', 'group' => 'contact', 'order' => 1],
            ['key' => 'noreply_email', 'display_name' => 'Email de envíos automáticos', 'value' => 'no-reply@desdechipiona.es', 'type' => 'text', 'group' => 'contact', 'order' => 2],
            ['key' => 'contact_address', 'display_name' => 'Ubicación', 'value' => 'Chipiona (Cádiz), Andalucía, España', 'type' => 'textarea', 'group' => 'contact', 'order' => 3],
            ['key' => 'facebook_url', 'display_name' => 'Facebook', 'value' => 'https://www.facebook.com/desdechipiona', 'type' => 'text', 'group' => 'social', 'order' => 1],
            ['key' => 'github_url', 'display_name' => 'GitHub', 'value' => 'https://github.com/raupulus/www.desdechipiona.es', 'type' => 'text', 'group' => 'social', 'order' => 2],
            ['key' => 'gitlab_url', 'display_name' => 'GitLab', 'value' => 'https://gitlab.com/raupulus/www.desdechipiona.es', 'type' => 'text', 'group' => 'social', 'order' => 3],
            ['key' => 'telegram_url', 'display_name' => 'Telegram', 'value' => 'https://t.me/desdechipiona', 'type' => 'text', 'group' => 'social', 'order' => 4],
            ['key' => 'youtube_url', 'display_name' => 'YouTube', 'value' => 'https://www.youtube.com/@desdechipiona', 'type' => 'text', 'group' => 'social', 'order' => 5],
            ['key' => 'author_url', 'display_name' => 'Web del Autor', 'value' => 'https://raupulus.dev', 'type' => 'text', 'group' => 'social', 'order' => 6],
            ['key' => 'default_meta_keywords', 'display_name' => 'Keywords por defecto', 'value' => 'Chipiona, historia de Chipiona, Faro de Chipiona, Corrales de Pesca, Virgen de Regla, Camaleón, Moscatel de Chipiona, Raúl Caro Pastorino', 'type' => 'text', 'group' => 'seo', 'order' => 1],
            ['key' => 'adsense_enabled', 'display_name' => 'Google AdSense activo (1 = sí, 0 = no)', 'value' => '0', 'type' => 'text', 'group' => 'ads', 'order' => 1],
            ['key' => 'adsense_client_id', 'display_name' => 'Google AdSense Client ID (ca-pub-...)', 'value' => '', 'type' => 'text', 'group' => 'ads', 'order' => 2],
            ['key' => 'adsense_slot_sidebar', 'display_name' => 'Google AdSense Slot Lateral (300x250)', 'value' => '', 'type' => 'text', 'group' => 'ads', 'order' => 3],
            ['key' => 'adsense_slot_horizontal', 'display_name' => 'Google AdSense Slot Horizontal (728x90)', 'value' => '', 'type' => 'text', 'group' => 'ads', 'order' => 4],
            ['key' => 'social_auto_publish_enabled', 'display_name' => 'Difusión automática en redes activa (1 = sí, 0 = no)', 'value' => '0', 'type' => 'text', 'group' => 'social_publishing', 'order' => 1],
            ['key' => 'social_telegram_enabled', 'display_name' => 'Publicación automática en Telegram activa (1 = sí, 0 = no)', 'value' => '1', 'type' => 'text', 'group' => 'social_publishing', 'order' => 2],
            ['key' => 'social_telegram_channel_id', 'display_name' => 'Canal o grupo destino de Telegram (ej. @desdechipiona)', 'value' => '', 'type' => 'text', 'group' => 'social_publishing', 'order' => 3],
            ['key' => 'social_interval_minutes', 'display_name' => 'Intervalo mínimo entre envíos en minutos (goteo anti-spam)', 'value' => '10', 'type' => 'number', 'group' => 'social_publishing', 'order' => 4],
            ['key' => 'social_window_start', 'display_name' => 'Hora inicio ventana de difusión (HH:MM, Europe/Madrid)', 'value' => '08:00', 'type' => 'text', 'group' => 'social_publishing', 'order' => 5],
            ['key' => 'social_window_end', 'display_name' => 'Hora fin ventana de difusión (HH:MM, Europe/Madrid)', 'value' => '22:00', 'type' => 'text', 'group' => 'social_publishing', 'order' => 6],
            ['key' => 'social_max_attempts', 'display_name' => 'Máximo de reintentos automáticos por envío', 'value' => '3', 'type' => 'number', 'group' => 'social_publishing', 'order' => 7],
        ];
        foreach ($s as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
