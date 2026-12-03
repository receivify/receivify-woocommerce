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
        $custom = isset($settings['custom_css']) ? self::scope_css((string) $settings['custom_css']) : '';
        if ($custom !== '') $css .= "\n" . $custom;
        return $css;
    }

    /** Remove what must never reach a <style> element: tags, @import, expressions. */
    public static function clean_css($css) {
        $css = wp_strip_all_tags((string) $css);
        $css = str_replace(array('<', '\\3c', '\\3C'), '', $css);
        $css = preg_replace('/@import[^;]*;?/i', '', $css);
        $css = preg_replace('/expression\s*\(|javascript\s*:|behavior\s*:/i', '', $css);
        return trim((string) $css);
    }

    /**
     * Prefix every selector with `.receivify-scope `. Handles plain rules,
     * @media / @supports (recursively) and keeps @keyframes / @font-face as
     * they are. Comments are dropped. Anything unbalanced is cut off.
     */
    public static function scope_css($css) {
        $css = self::clean_css($css);
        if ($css === '') return '';
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        return self::scope_block((string) $css);
    }

    private static function scope_block($css) {
        $out = '';
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $open = strpos($css, '{', $i);
            if ($open === false) break;
            $prelude = trim(substr($css, $i, $open - $i));
            $close = self::matching_brace($css, $open);
            if ($close === -1) break;   // unbalanced: drop the rest
            $body = substr($css, $open + 1, $close - $open - 1);
            $i = $close + 1;
            if ($prelude === '') continue;
            $lower = strtolower($prelude);
            if (strpos($lower, '@media') === 0 || strpos($lower, '@supports') === 0) {
                $out .= $prelude . '{' . self::scope_block($body) . '}';
            } elseif (strpos($lower, '@keyframes') === 0 || strpos($lower, '@font-face') === 0 || strpos($lower, '@-webkit-keyframes') === 0) {
                $out .= $prelude . '{' . $body . '}';
            } elseif ($prelude[0] === '@') {
                continue;   // other at-rules are not supported here
            } else {
                $selectors = array();
                foreach (explode(',', $prelude) as $sel) {
                    $sel = trim($sel);
                    if ($sel === '') continue;
                    // `.receivify-scope` itself, or :root/html/body, target the wrapper.
                    if ($sel === ':root' || $sel === 'html' || $sel === 'body' || $sel === '.receivify-scope') $selectors[] = '.receivify-scope';
                    elseif (strpos($sel, '.receivify-scope') === 0) $selectors[] = $sel;
                    else $selectors[] = '.receivify-scope ' . $sel;
                }
                if ($selectors) $out .= implode(',', $selectors) . '{' . $body . '}';
            }
            $out .= "\n";
        }
        return trim($out);
    }

    private static function matching_brace($css, $open) {
        $depth = 0;
        $len = strlen($css);
        for ($j = $open; $j < $len; $j++) {
            if ($css[$j] === '{') $depth++;
            elseif ($css[$j] === '}') {
                $depth--;
                if ($depth === 0) return $j;
            }
        }
        return -1;
    }

    /** Replace {placeholders} in a merchant text. Values are plain text. */
    public static function fill($text, $vars) {
        $map = array();
        foreach ($vars as $k => $v) $map['{' . $k . '}'] = (string) $v;
        return strtr((string) $text, $map);
    }
}
