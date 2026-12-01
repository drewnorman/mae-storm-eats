<?php

declare(strict_types=1);

use MaeStorm\Eats\Activation;
use MaeStorm\Eats\BrowserImport;
use MaeStorm\Eats\PinImportStore;
use MaeStorm\Eats\RecipeMeta;

chdir('/var/www/html');
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$failures = [];
$admin_user = getenv('MAE_STORM_EATS_DEV_ADMIN_USER') ?: 'admin';
$admin_password = getenv('MAE_STORM_EATS_DEV_ADMIN_PASSWORD') ?: 'password';

if (! is_blog_installed()) {
    $failures[] = 'WordPress is not installed.';
}

if (! is_plugin_active('mae-storm-eats/mae-storm-eats.php')) {
    $failures[] = 'Mae Storm Eats plugin is inactive.';
}

if (get_stylesheet() !== 'mae-storm-eats') {
    $failures[] = 'Mae Storm Eats theme is inactive.';
}

if (! class_exists(\Timber\Timber::class)) {
    $failures[] = 'Timber is unavailable.';
}

foreach (['app.css', 'app.js'] as $asset) {
    if (! is_file(get_theme_root() . '/mae-storm-eats/assets/dist/' . $asset)) {
        $failures[] = "Theme asset {$asset} is unavailable.";
    }
}

$authenticated_user = wp_authenticate($admin_user, $admin_password);

if (is_wp_error($authenticated_user) || $authenticated_user->user_login !== $admin_user) {
    $failures[] = "Local administrator {$admin_user} could not authenticate.";
}

$context = stream_context_create([
    'http' => [
        'ignore_errors' => true,
        'timeout' => 10,
    ],
]);
$response = file_get_contents('http://127.0.0.1/', false, $context);

if (! is_string($response) || ! str_contains($response, 'name="mae_storm_eats_password"')
    || str_contains($response, 'data-conversions-toggle')) {
    $failures[] = 'Apache did not render the private-access page.';
}

$import_user = get_user_by('login', 'pinterest-importer');
$application_password_uuid = null;

if (! $import_user instanceof WP_User) {
    $failures[] = 'Pinterest importer user is unavailable.';
} else {
    $created = WP_Application_Passwords::create_new_application_password($import_user->ID, [
        'name' => 'development boot smoke',
    ]);

    if (is_wp_error($created)) {
        $failures[] = 'Could not create a temporary Application Password.';
    } else {
        [$application_password, $application_password_item] = $created;
        $application_password_uuid = $application_password_item['uuid'];
        $authorization = 'Basic ' . base64_encode($import_user->user_login . ':' . $application_password);

        try {
            $authenticated_context = stream_context_create([
                'http' => [
                    'header' => "Authorization: {$authorization}\r\n",
                    'ignore_errors' => true,
                    'timeout' => 10,
                ],
            ]);
            $authenticated_response = file_get_contents(
                'http://127.0.0.1/wp-json/mae-storm-eats/v1/pinterest-imports/status',
                false,
                $authenticated_context
            );
            $authenticated_body = is_string($authenticated_response) ? json_decode($authenticated_response, true) : null;

            if (($authenticated_body['authenticated'] ?? false) !== true) {
                $failures[] = 'Application Password did not authenticate through Apache.';
            }

            $invalid_context = stream_context_create([
                'http' => [
                    'header' => 'Authorization: Basic ' . base64_encode($import_user->user_login . ':definitelywrong') . "\r\n",
                    'ignore_errors' => true,
                    'timeout' => 10,
                ],
            ]);
            $invalid_response = file_get_contents(
                'http://127.0.0.1/wp-json/mae-storm-eats/v1/pinterest-imports/status',
                false,
                $invalid_context
            );
            $invalid_body = is_string($invalid_response) ? json_decode($invalid_response, true) : null;

            if (($invalid_body['code'] ?? '') !== 'incorrect_password') {
                $failures[] = 'Invalid Application Password did not return the authentication-specific error.';
            }
        } finally {
            WP_Application_Passwords::delete_application_password($import_user->ID, $application_password_uuid);
        }
    }
}

$pin_id = (string) random_int(1_000_000, 9_999_999);
$source_url = "https://1.1.1.1/recipe-{$pin_id}";
$image_url = "{$source_url}.jpg";
$requested_urls = [];
$intercept_source = static function (mixed $response, array $args, string $url) use ($source_url, $image_url, &$requested_urls): array|WP_Error {
    $requested_urls[] = $url;
    if ($url !== $source_url) {
        return new WP_Error('unexpected_smoke_request', 'The importer requested an unexpected URL.');
    }

    return [
        'response' => ['code' => 200, 'message' => 'OK'],
        'body' => '<script type="application/ld+json">' . wp_json_encode([
            '@type' => 'Recipe',
            'name' => 'Source image smoke recipe',
            'image' => $image_url,
            'recipeIngredient' => ['1 cup water'],
            'recipeInstructions' => ['Boil.'],
        ]) . '</script>',
    ];
};
$recipe_id = 0;
$legacy_image_hook = 'mae_storm_eats_backfill_images';
$legacy_queue_option = 'mae_storm_eats_image_backfill_queue';
add_filter('pre_http_request', $intercept_source, 10, 3);
try {
    $request = new WP_REST_Request('POST');
    $request->set_url_params(['pin_id' => $pin_id]);
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode([
        'pin_url' => "https://www.pinterest.com/pin/{$pin_id}/",
        'source_url' => $source_url,
    ]));
    $result = (new BrowserImport())->resolve($request);
    $recipe_id = (int) ((new PinImportStore())->get($pin_id)['recipe_id'] ?? 0);
    if (! $result instanceof WP_REST_Response || ($result->get_data()['status'] ?? '') !== 'complete' || ! $recipe_id) {
        $failures[] = 'The source recipe import did not complete.';
    } else {
        if ((get_post_meta($recipe_id, RecipeMeta::META_IMAGES, true)[0]['url'] ?? '') !== $image_url) {
            $failures[] = 'The source image reference was lost.';
        }
        update_option('mae_storm_eats_schema_version', 4);
        update_option($legacy_queue_option, [$recipe_id]);
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, $legacy_image_hook);
        Activation::upgrade();
        do_action($legacy_image_hook);
        if (wp_next_scheduled($legacy_image_hook) !== false || get_option($legacy_queue_option) !== false) {
            $failures[] = 'The old image backfill survived the plugin upgrade.';
        }
        if (has_post_thumbnail($recipe_id) || get_attached_media('image', $recipe_id) !== []) {
            $failures[] = 'The source recipe import attached an image.';
        }
    }
    if ($requested_urls !== [$source_url]) {
        $failures[] = 'The source recipe import or upgrade attempted an image download.';
    }
} finally {
    remove_filter('pre_http_request', $intercept_source, 10);
    if ($recipe_id) {
        wp_delete_post($recipe_id, true);
    }
    $pin_record_id = (new PinImportStore())->find($pin_id);
    if ($pin_record_id) {
        wp_delete_post($pin_record_id, true);
    }
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "WordPress development stack verification passed.\n");
