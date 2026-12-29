<?php
/**
 * Appearance settings -> CSS. Everything the merchant sets is turned into
 * --receivify-* CSS variables on `.receivify-scope`, the wrapper the plugin
 * puts around every box it renders (checkout picker, block checkout picker,
 * order-pay page, thank-you message). Template overrides stay inside it too.
 *
 * Colours are validated to #rrggbb, sizes to integers in range, and custom CSS
 * is stripped of HTML and @import and has every selector prefixed with
 * `.receivify-scope`, so it cannot restyle the rest of the shop or break out
 * of the <style> element it is printed in.
 */

if (!defined('ABSPATH')) exit;

final class Receivify_Appearance {
    /** '#rrggbb' (lowercase) or '' for anything else. Accepts #rgb. */
    public static function color($value) {
        $value = strtolower(trim((string) $value));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m)) return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        return preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : '';
    }

    /** Black or white text for a background colour (WCAG relative luminance). */
    public static function contrast_text($hex) {
        $hex = self::color($hex);
        if ($hex === '') return '#ffffff';
        $rgb = array(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
        $lin = array();
        foreach ($rgb as $c) {
            $c = $c / 255;
            $lin[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        }
        $lum = 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
        return $lum > 0.179 ? '#111827' : '#ffffff';
    }

    /** Classes for the .receivify-scope wrapper. */
    public static function scope_classes($settings) {
        $theme = isset($settings['theme']) ? (string) $settings['theme'] : 'light';
        $classes = array('receivify-scope');
        if ($theme === 'dark' || $theme === 'auto') $classes[] = 'receivify-theme-' . $theme;
        return implode(' ', $classes);
    }

    /** Classes for the coin picker fieldset (layout and shown pieces). */
    public static function picker_classes($settings) {
        $layout = isset($settings['picker_layout']) ? (string) $settings['picker_layout'] : 'grid';
        $classes = array('receivify-coins');
        if ($layout === 'list' || $layout === 'compact') $classes[] = 'receivify-coins--' . $layout;
        if (isset($settings['show_logos']) && $settings['show_logos'] === 'no') $classes[] = 'receivify-coins--no-logos';
        if (isset($settings['show_badges']) && $settings['show_badges'] === 'no') $classes[] = 'receivify-coins--no-badges';
        if (isset($settings['show_names']) && $settings['show_names'] === 'yes') $classes[] = 'receivify-coins--names';
        return implode(' ', $classes);
    }

    /**
     * The inline CSS: variables, then the merchant's scoped custom CSS. Printed
     * after the plugin stylesheet, so at equal specificity it wins.
     */
    public static function inline_css($settings) {
        $vars = array();
        $accent = self::color(isset($settings['accent_color']) ? $settings['accent_color'] : '');
        if ($accent !== '') {
            $vars[] = '--receivify-accent:' . $accent;
            $vars[] = '--receivify-accent-text:' . self::contrast_text($accent);
        }
        $text = self::color(isset($settings['text_color']) ? $settings['text_color'] : '');
        if ($text !== '') $vars[] = '--receivify-text:' . $text;
        $bg = self::color(isset($settings['bg_color']) ? $settings['bg_color'] : '');
        if ($bg !== '') $vars[] = '--receivify-bg:' . $bg;
        $radius = isset($settings['border_radius']) ? trim((string) $settings['border_radius']) : '';
        if ($radius !== '' && ctype_digit($radius)) $vars[] = '--receivify-radius:' . min(32, (int) $radius) . 'px';
        $scale = isset($settings['font_scale']) ? (string) $settings['font_scale'] : '100';
        if (in_array($scale, array('90', '110', '125'), true)) $vars[] = '--receivify-font-scale:' . ((int) $scale / 100);

        $css = '';
        if ($vars) {
            $css .= '.receivify-scope,.receivify-scope .receivify-checkout,.receivify-scope .receivify-coins{' . implode(';', $vars) . '}';
        }
        return $css;
    }

    /** Replace {placeholders} in a merchant text. Values are plain text. */
    public static function fill($text, $vars) {
        $map = array();
        foreach ($vars as $k => $v) $map['{' . $k . '}'] = (string) $v;
        return strtr((string) $text, $map);
    }
}
