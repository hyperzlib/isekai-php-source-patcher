<?php
namespace Isekai\Patcher\Storage;

use RuntimeException;

class Transaction {
    public function __construct(private string $journal) {
    }

    public static function read(string $path): ?string {
        if (is_link($path))
            throw new RuntimeException("Unexpected link $path");
        if (!file_exists($path))
            return null;
        $bytes = file_get_contents($path);
        if ($bytes === false)
            throw new RuntimeException("Cannot read $path");
        return $bytes;
    }

    private function write(string $file, ?string $value, int $mode, bool $lint = false): void {
        if ($value === null) {
            if (file_exists($file) && !unlink($file))
                throw new RuntimeException("Cannot delete $file");
            return;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true))
            throw new RuntimeException("Cannot create $dir");
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (file_put_contents($tmp, $value) !== strlen($value) || !chmod($tmp, $mode)) {
                throw new RuntimeException("Cannot stage $file");
            }
            if ($lint) {
                $process = proc_open([PHP_BINARY, '-l', $tmp], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                if (proc_close($process) !== 0)
                    throw new RuntimeException("$file $output");
                return;
            }
            if (!rename($tmp, $file))
                throw new RuntimeException("Cannot replace $file");
        } finally {
            if (file_exists($tmp))
                unlink($tmp);
        }
    }

    public function lint(string $path, string $bytes): void {
        $this->write($path, $bytes, fileperms($path) & 0777, true);
    }

    public function recover(): void {
        $json = self::read($this->journal);
        if ($json === null)
            return;
        foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR) as $path => [$bytes, $mode, $after]) {
            $old = $bytes === null ? null : base64_decode($bytes, true);
            $now = self::read($path);
            if ($now === $old)
                continue;
            if (($now === null ? null : md5($now)) !== $after)
                throw new RuntimeException("Recovery conflict $path");
            $this->write($path, $old, $mode);
        }
        if (!unlink($this->journal))
            throw new RuntimeException('Cannot remove journal');
    }

    public function commit(array $changes): void {
        if (!$changes)
            return;
        $journal = [];
        foreach ($changes as $path => [$old, $new]) {
            if ($old !== self::read($path))
                throw new RuntimeException("Concurrent modification $path");
            $mode = $old === null ? 0600 : fileperms($path) & 0777;
            $journal[$path] = [$old === null ? null : base64_encode($old), $mode, $new === null ? null : md5($new)];
            if (str_ends_with($path, '.php'))
                $this->write($path, $new, $mode, true);
        }
        $this->write($this->journal, json_encode($journal, JSON_THROW_ON_ERROR), 0600);
        try {
            foreach ($changes as $path => [$old, $new]) {
                $this->write($path, $new, $journal[$path][1]);
            }
            if (!unlink($this->journal))
                throw new RuntimeException('Cannot finish transaction');
        } catch (\Throwable $e) {
            $this->recover();
            throw $e;
        }
    }
}
