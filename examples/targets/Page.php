<?php
namespace Example;

class Page
{
    public function parseTitle(string $request): string
    {
        $ret = trim($request);
        return $ret;
    }

    public function version(): int
    {
        return 0;
    }
}
