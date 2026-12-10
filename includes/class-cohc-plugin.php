<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Wires the REST endpoint, the wp-admin screen and the WP-Cron events. */
final class COHC_Plugin
{
    public const PAGE = 'healthcheck-controleonline';

    /** @var bool */
    private static $registrationPending = false;

    public static function boot(): void
    {
        add_action('rest_api_init', array(self::class, 'routes'));
        add_action('admin_init', array(self::class, 'registerSettings'));
        add_action('admin_menu', array(self::class, 'menu'));
        add_action('admin_post_cohc_register', array(self::class, 'registerNow'));
        add_action(COHC_Registrar::RETRY_HOOK, array(self::class, 'cron'));
        add_action(COHC_Registrar::DAILY_HOOK, array(self::class, 'cronDaily'));
        add_filter('cron_schedules', array(self::class, 'cronSchedules'));
        add_action(COHC_Metrics::CRON_HOOK, array(self::class, 'collectMetrics'));
        add_action('init', array(self::class, 'scheduleMetrics'));
        foreach (array(COHC_Settings::OPTION, COHC_Settings::TOKEN_OPTION) as $option) {
            add_action('add_option_' . $option, array(self::class, 'settingsChanged'));
            add_action('update_option_' . $option, array(self::class, 'settingsChanged'));
        }
        register_activation_hook(COHC_FILE, array(self::class, 'activate'));
        register_deactivation_hook(COHC_FILE, array(self::class, 'deactivate'));
    }

    public static function routes(): void
    {
        register_rest_route('controleonline/v1', '/health', array(
            'methods' => 'GET',
            'callback' => array(self::class, 'health'),
            'permission_callback' => '__return_true',
        ));
    }

    /** @return WP_REST_Response */
    public static function health()
    {
        global $wpdb;
        $report = COHC_Report::build(static function () use ($wpdb): bool {
            $previous = $wpdb->suppress_errors(true);
            $ok = '1' === (string) $wpdb->get_var('SELECT 1');
            $wpdb->suppress_errors($previous);

            return $ok;
        }, COHC_Settings::get()['version'], COHC_Metrics::forSite());

        $response = new WP_REST_Response($report, COHC_Report::httpStatus($report));
        $response->header('Cache-Control', 'no-store, max-age=0');

        return $response;
    }

    public static function activate(): void
    {
        if (!wp_next_scheduled(COHC_Registrar::DAILY_HOOK)) {
            wp_schedule_event(time() + COHC_Registrar::RENEW_SECONDS, 'daily', COHC_Registrar::DAILY_HOOK);
        }
        self::scheduleMetrics();
        COHC_Registrar::run(true);
    }

    /** @param array<string, array{interval: int, display: string}> $schedules */
    public static function cronSchedules($schedules): array
    {
        $schedules = is_array($schedules) ? $schedules : array();
        $schedules[COHC_Metrics::CRON_SCHEDULE] = array('interval' => COHC_Metrics::INTERVAL, 'display' => 'Healthcheck Controle Online (1 min)');

        return $schedules;
    }

    /** Server metrics every minute by WP-Cron (also after plugin updates, which skip the activation hook). */
    public static function scheduleMetrics(): void
    {
        if (!wp_next_scheduled(COHC_Metrics::CRON_HOOK)) {
            wp_schedule_event(time() + 5, COHC_Metrics::CRON_SCHEDULE, COHC_Metrics::CRON_HOOK);
        }
    }

    public static function collectMetrics(): void
    {
        COHC_Metrics::forSite()->refresh(false);
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(COHC_Metrics::CRON_HOOK);
        wp_clear_scheduled_hook(COHC_Registrar::DAILY_HOOK);
        wp_clear_scheduled_hook(COHC_Registrar::RETRY_HOOK);
    }

    public static function cron(): void
    {
        COHC_Registrar::run(false);
    }

    public static function cronDaily(): void
    {
        COHC_Registrar::run(true);
    }

    /** Settings and token may both change in one save: register once, at the end of the request. */
    public static function settingsChanged(): void
    {
        if (!self::$registrationPending) {
            self::$registrationPending = true;
            add_action('shutdown', array(self::class, 'registerPending'));
        }
    }

    public static function registerPending(): void
    {
        self::$registrationPending = false;
        COHC_Registrar::run(true);
    }

    public static function registerNow(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'healthcheck-controleonline'), '', array('response' => 403));
        }
        check_admin_referer('cohc_register');
        COHC_Registrar::run(true);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE . '&cohc_registered=1'));
        exit;
    }

    public static function registerSettings(): void
    {
        register_setting(self::PAGE, COHC_Settings::OPTION, array(
            'type' => 'array',
            'sanitize_callback' => array(COHC_Settings::class, 'sanitize'),
            'default' => COHC_Settings::defaults(),
            'show_in_rest' => false,
        ));
        register_setting(self::PAGE, COHC_Settings::TOKEN_OPTION, array(
            'type' => 'string',
            'sanitize_callback' => array(COHC_Settings::class, 'sanitizeToken'),
            'default' => '',
            'show_in_rest' => false,
        ));
    }

    public static function menu(): void
    {
        add_options_page('Healthcheck Controle Online', 'Healthcheck', 'manage_options', self::PAGE, array(self::class, 'page'));
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = COHC_Settings::get();
        $state = get_option(COHC_Registrar::STATE_OPTION, array());
        $hasToken = '' !== COHC_Settings::token();
        $field = static function (string $key): string {
            return esc_attr(COHC_Settings::OPTION . '[' . $key . ']');
        };
        ?>
        <div class="wrap">
            <h1>Healthcheck Controle Online</h1>
            <p>Endpoint: <code><?php echo esc_html(rest_url('controleonline/v1/health')); ?></code></p>
            <form method="post" action="options.php">
                <?php settings_fields(self::PAGE); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="cohc-monitors">Monitores</label></th>
                        <td><textarea id="cohc-monitors" name="<?php echo $field('monitors'); ?>" rows="4" cols="60" class="large-text code"><?php echo esc_textarea(implode("\n", $s['monitors'])); ?></textarea>
                        <p class="description">Uma URL por linha (ex.: https://c3po.controleonline.com).</p></td></tr>
                    <tr><th scope="row"><label for="cohc-client">Cliente</label></th>
                        <td><input id="cohc-client" name="<?php echo $field('client'); ?>" value="<?php echo esc_attr($s['client']); ?>" class="regular-text" pattern="[a-z0-9][a-z0-9-]{0,59}">
                        <p class="description">Identificador da empresa no monitor.</p></td></tr>
                    <tr><th scope="row"><label for="cohc-token">Token de registro</label></th>
                        <td><input id="cohc-token" type="password" name="<?php echo esc_attr(COHC_Settings::TOKEN_OPTION); ?>" value="" class="regular-text" autocomplete="new-password">
                        <p class="description"><?php echo $hasToken ? 'Token configurado. Deixe em branco para manter.' : 'Nenhum token configurado. Gere em Configurações do monitor.'; ?></p></td></tr>
                    <tr><th scope="row"><label for="cohc-name">Nome do serviço</label></th>
                        <td><input id="cohc-name" name="<?php echo $field('name'); ?>" value="<?php echo esc_attr($s['name']); ?>" class="regular-text" placeholder="<?php echo esc_attr(get_bloginfo('name')); ?>"></td></tr>
                    <tr><th scope="row"><label for="cohc-env">Ambiente</label></th>
                        <td><input id="cohc-env" name="<?php echo $field('environment'); ?>" value="<?php echo esc_attr($s['environment']); ?>" class="regular-text"></td></tr>
                    <tr><th scope="row"><label for="cohc-version">Versão do site</label></th>
                        <td><input id="cohc-version" name="<?php echo $field('version'); ?>" value="<?php echo esc_attr($s['version']); ?>" class="regular-text">
                        <p class="description">Aparece no healthcheck. A versão do WordPress e dos plugins nunca é exposta.</p></td></tr>
                </table>
                <?php submit_button('Salvar e registrar'); ?>
            </form>

            <h2>Registro nos monitores</h2>
            <table class="widefat striped"><thead><tr><th>Monitor</th><th>Situação</th><th>Último envio</th><th>Próxima tentativa</th></tr></thead><tbody>
            <?php if (!is_array($state) || array() === $state) : ?>
                <tr><td colspan="4">Nenhum registro ainda.</td></tr>
            <?php else : foreach ($state as $monitor => $r) : ?>
                <tr><td><?php echo esc_html($monitor); ?></td>
                    <td><?php echo esc_html(('registered' === ($r['status'] ?? '') ? 'registrado' : ('rejected' === ($r['status'] ?? '') ? 'recusado' : 'erro')) . (isset($r['error']) ? ' (' . $r['error'] . ')' : '')); ?></td>
                    <td><?php echo esc_html(isset($r['at']) ? wp_date('d/m/Y H:i', (int) $r['at']) : '—'); ?></td>
                    <td><?php echo esc_html(isset($r['next_at']) ? wp_date('d/m/Y H:i', (int) $r['next_at']) : '—'); ?></td></tr>
            <?php endforeach; endif; ?>
            </tbody></table>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cohc_register">
                <?php wp_nonce_field('cohc_register'); ?>
                <?php submit_button('Registrar agora', 'secondary'); ?>
            </form>
        </div>
        <?php
    }
}
