<?php

declare(strict_types=1);

namespace Staatic\WordPress\Util;

/**
 * enqueue_block_editor_assets fires on every screen that hosts a block editor: the post
 * editor, but also the widgets screen and the Customizer (WordPress 5.8+) and the site editor
 * (5.9+). Scripts that need wp-editor or wp-edit-post belong in the post editor only:
 * WordPress 5.8+ reports wp-editor next to the widgets editor as incorrect.
 */
final class PostEditorScreen
{
    /**
     * @param object|null $screen A WP_Screen; the current screen when omitted.
     */
    public static function is($screen = null): bool
    {
        if (func_num_args() === 0) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        }
        if (!is_object($screen) || ($screen->base ?? null) !== 'post') {
            return \false;
        }

        return !method_exists($screen, 'is_block_editor') || $screen->is_block_editor();
    }
}
