<?php
/**
 * WPML's `WPML\Setup\Option`, in the one method this plugin calls.
 */
declare(strict_types=1);

namespace WPML\Setup;

final class Option {
    public static function shouldTranslateEverything() {
        if (\WpStub::$wpml_translate_everything_throws) {
            throw new \RuntimeException('WPML setup option unreadable');
        }
        return \WpStub::$wpml_translate_everything;
    }
}
