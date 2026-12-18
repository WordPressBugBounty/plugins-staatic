<?php

declare(strict_types=1);

namespace Staatic\WordPress\Request;

/**
 * WP_Async_Request's loopback carries only this request's cookies and checks the nonce as their user.
 * Without a login cookie (e.g. an application password) it runs logged out: sign it for user 0.
 */
trait SignsLoopbackForCookieUser
{
    protected function get_query_args()
    {
        $userId = get_current_user_id();
        if ($userId === 0 || $this->hasAuthCookie()) {
            return parent::get_query_args();
        }
        wp_set_current_user(0);

        try {
            return parent::get_query_args();
        } finally {
            wp_set_current_user($userId);
        }
    }

    private function hasAuthCookie(): bool
    {
        foreach ([\LOGGED_IN_COOKIE, \AUTH_COOKIE, \SECURE_AUTH_COOKIE] as $cookie) {
            if (!empty($_COOKIE[$cookie])) {
                return \true;
            }
        }

        return \false;
    }
}
