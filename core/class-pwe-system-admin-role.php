<?php

if (!defined('ABSPATH')) {
    exit;
}

// Create custom roles
add_action('init', function () {

    // Get administrator capabilities
    $admin_role = get_role('administrator');

    if (!$admin_role) {
        return;
    }


    // Create Web Developer role with administrator permissions
    if (!get_role('web-dev')) {

        add_role(
            'web-dev',
            'Web Developer',
            $admin_role->capabilities
        );

    } else {

        // Update role permissions if role already exists
        $web_dev_role = get_role('web-dev');

        foreach ($admin_role->capabilities as $cap => $enabled) {
            $web_dev_role->add_cap($cap, $enabled);
        }
    }

});

// Sync users + assign roles
add_action('init', function () {

    $users_data = [
        [
            'username' => 'Anton',
            'email'    => 'anton.melnychuk@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'PiotrK',
            'email'    => 'piotr.krupniewski@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'jakub.chola',
            'email'    => 'jakub.chola@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'Marek',
            'email'    => 'marek.rumianek@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'PiotrB',
            'email'    => 'piotr.bargiel@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'Sergiusz',
            'email'    => 's.skrypnychenko@warsawexpo.eu',
            'roles'    => ['administrator', 'web-dev'],
        ],
        [
            'username' => 'JakubG',
            'email'    => 'jakub.goral@warsawexpo.eu',
            'roles'    => ['administrator'],
        ],
    ];

    foreach ($users_data as $user_data) {

        $user = get_user_by('email', $user_data['email']);

        // Create user if not exists
        if (!$user) {

            $user_id = wp_create_user(
                $user_data['username'],
                wp_generate_password(12, true, true),
                $user_data['email']
            );


            if (is_wp_error($user_id)) {
                error_log('User create error: ' . $user_data['email']);
                continue;
            }

            $user = new WP_User($user_id);
        }


        // Add required roles
        foreach ($user_data['roles'] as $role) {

            if (!in_array($role, (array) $user->roles, true)) {
                $user->add_role($role);
            }

        }

    }

});

// Create PixelYourSite Manager role
add_action('init', function () {

    if (!get_role('pixel-manager')) {
        add_role(
            'pixel-manager',
            'PixelYourSite Manager',
            [
                'read'       => true,
                'manage_pys' => true,
            ]
        );
    }

    // Ensure required capability exists
    get_role('pixel-manager')->add_cap('manage_pys');

    // User configuration
    $email    = 'artem.kyselov@warsawexpo.eu';
    $username = 'ArtemK';

    $user = get_user_by('email', $email);

    // Create user if not exists
    if (!$user) {

        $user_id = wp_insert_user([
            'user_login'   => $username,
            'user_email'   => $email,
            'user_pass'    => wp_generate_password(16, true, true),
            'display_name' => 'Artem Kyselov',
            'role'         => 'pixel-manager',
        ]);

        if (is_wp_error($user_id)) {
            error_log('User create error: ' . $email);
            return;
        }

        $user = new WP_User($user_id);
    }

    // Ensure user has only PixelYourSite Manager role
    if ($user->roles !== ['pixel-manager']) {
        $user->set_role('pixel-manager');
    }

});

// Restrict admin menu for PixelYourSite Manager
add_action('admin_menu', function () {

    $user = wp_get_current_user();

    if (!in_array('pixel-manager', (array) $user->roles, true)
        || current_user_can('manage_options')) {
        return;
    }

    global $menu;

    foreach ($menu as $item) {

        $slug = $item[2] ?? '';

        if (stripos($slug, 'pixel') === false
            && stripos($slug, 'pys') === false) {

            remove_menu_page($slug);
        }
    }

}, 9999);