<?php
namespace Isekai\Patcher\Compiler;

use RuntimeException;

class Markers {
    public static function render(string $key, array $info, string $body, string $indent, string $nl): string {
        $meta = json_encode($info, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return base64_decode($info['prefix']) . "// Start $key Patch$nl"
            . $indent . "// @patch version={$info['version']} source={$info['source']} code={$info['code']} meta=$meta$nl"
            . $body . $indent . "// End $key Patch" . base64_decode($info['suffix']);
    }

    // Keep non-selected blocks byte-for-byte during a selective revert.
    public static function restore(string $text, array $backups, ?string $only = null): array {
        [$text, $seen, $remaining] = InlineMarkers::restore($text, $backups, $only);
        $inline = count($seen);
        $cursor = 0;
        $result = '';
        $pattern = '~// Start (\S+#\d+) Patch(\r?\n)([ \t]*)// @patch [^\r\n]*? meta=([^\r\n]+)\2~';
        while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $cursor)) {
            $key = $m[1][0];
            $info = json_decode($m[4][0], true, 512, JSON_THROW_ON_ERROR);
            $at = $m[0][1] - strlen(base64_decode($info['prefix']));
            $bodyAt = $m[0][1] + strlen($m[0][0]);
            $end = strpos($text, $m[3][0] . "// End $key Patch", $bodyAt);
            if ($at < $cursor || $end === false || isset($seen[$key]) || $key !== $info['id'] . '#' . $info['index']) {
                throw new RuntimeException("Broken marker $key");
            }
            $body = substr($text, $bodyAt, $end - $bodyAt);
            $block = self::render($key, $info, $body, $m[3][0], $m[2][0]);
            if (md5($body) !== $info['code'] || substr($text, $at, strlen($block)) !== $block) {
                throw new RuntimeException("Modified patch $key");
            }
            $old = '';
            if ($info['original'] !== md5('')) {
                $backup = $backups[$key] ?? throw new RuntimeException("Missing backup $key");
                $old = base64_decode($backup['bytes'], true);
                unset($backup['bytes']);
                if ($backup !== $info || $old === false || md5($old) !== $info['original']) {
                    throw new RuntimeException("Invalid backup $key");
                }
            }
            $seen[$key] = $info;
            $keep = $only !== null && $only !== $info['package'] && $only !== $info['id'];
            if ($keep && isset($backups[$key]))
                $remaining[$key] = $backups[$key];
            $result .= substr($text, $cursor, $at - $cursor) . ($keep ? $block : $old);
            $cursor = $at + strlen($block);
        }
        if (array_diff_key($backups, $seen) || preg_match_all('~^[ \t]*// @patch version=~m', $text) !== count($seen) - $inline) {
            throw new RuntimeException('Orphaned backup or damaged marker');
        }
        return [$result . substr($text, $cursor), $seen, $remaining];
    }
}
