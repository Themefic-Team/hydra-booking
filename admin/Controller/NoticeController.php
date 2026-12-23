<?php

namespace HydraBooking\Admin\Controller;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class NoticeController
{
    private $api_base_url;

    // Constructor
    public function __construct()
    {
        $this->api_base_url = 'https://portal.themefic.com/wp-admin/admin-ajax.php';

        add_action('wp_ajax_tfhb_user_registration_license', [$this, 'tfhb_user_registration_license_callback']);
        add_action('wp_ajax_tfhb_cart_item_license', [$this, 'tfhb_cart_item_license_callback']);
    }

    // Register Callback
    public function tfhb_user_registration_license_callback()
    {
        check_ajax_referer('wp_rest', 'nonce');

        if (!isset($_POST['email']) || !is_email(wp_unslash($_POST['email']))) {
            wp_send_json_error(['message' => __('Invalid email address.', 'hydra-booking')]);
        }

        $email = sanitize_email(wp_unslash($_POST['email']));
        $api_url = $this->api_base_url . '?action=tfur_user_register';

        // The portal creates the account, generates the license and sends the e-mail
        // in the same request, so it can take a while. Never forward the site's own
        // cookies (auth cookies) to the remote portal.
        $response = wp_remote_post($api_url, [
            'timeout' => 45,
            'body'    => [
                'key' => $email,
                'url' => TFHB_URL
            ],
        ]);

        if (is_wp_error($response)) {
            $error_message = $response->get_error_message();

            // The request timed out on our side, but the portal usually finishes the
            // registration and mails the key anyway. Move the user to the key step.
            if (false !== stripos($error_message, 'timed out') || false !== stripos($error_message, 'cURL error 28')) {
                wp_send_json_success([
                    'status'  => 'pending',
                    'message' => __('The license server is taking longer than usual. If the license key arrived in your inbox, paste it below.', 'hydra-booking'),
                ]);
            }

            /* translators: %s: Error message */
            wp_send_json_error(['message' => sprintf(__('API request failed: %s', 'hydra-booking'), $error_message)]);
        }

        $raw_body      = preg_replace('/^\xEF\xBB\xBF/', '', trim(wp_remote_retrieve_body($response)));
        $response_body = json_decode($raw_body, true);

        if (!is_array($response_body)) {
            wp_send_json_error([
                'message' => __('Unexpected response from the license server. If you received the license key by e-mail, paste it using "I already have a license key".', 'hydra-booking'),
            ]);
        }

        $data = isset($response_body['data']) && is_array($response_body['data']) ? $response_body['data'] : [];

        // Already registered on the portal: the key must be taken from the portal.
        if (!empty($data['exits'])) {
            wp_send_json_error([
                'message' => !empty($data['message']) ? $data['message'] : __('This email is already registered.', 'hydra-booking'),
                'exits'   => true,
            ]);
        }

        // New registration: account + license created and mailed.
        if (!empty($data['status'])) {
            wp_send_json_success([
                'status'  => 'sent',
                'message' => __('Check your inbox and set a password for free licensing!', 'hydra-booking'),
            ]);
        }

        wp_send_json_error(['message' => !empty($data['message']) ? $data['message'] : __('Something went wrong.', 'hydra-booking')]);
    }

    // Add To Cart Callback
    public function tfhb_cart_item_license_callback()
    {
        check_ajax_referer('wp_rest', 'nonce');

        if (!isset($_POST['key'])) {
            wp_send_json_error(['message' => __('Invalid Key.', 'hydra-booking')]);
        }

        $key = sanitize_text_field(wp_unslash($_POST['key']));
        $api_url = $this->api_base_url . '?action=tfur_user_add_to_cart';

        $response = wp_remote_post($api_url, [
            'timeout' => 10,
            'body'    => [
                'key' => $key,
                'url' => TFHB_URL
            ],
        ]);

        if (is_wp_error($response)) {
            /* translators: %s: Error message */
            wp_send_json_error(['message' => sprintf(__('API request failed: %s', 'hydra-booking'), $response->get_error_message())]);
        }

        $response_body = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($response_body['data']['message'])) {
            wp_send_json_success([
                'message' => __('Product added to remote cart successfully!', 'hydra-booking'),
                'url' => $response_body['data']['cart_url']
            ]);
        } else {
            wp_send_json_error(['message' => $response_body['data']['message'] ?? __('Something went wrong.', 'hydra-booking')]);
        }

        wp_die();
    }
}
