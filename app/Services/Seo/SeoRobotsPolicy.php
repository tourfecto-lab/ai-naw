<?php

/** robots.txt access rules: matching UA groups, longest path, Allow wins a tie. */
final class SeoRobotsPolicy
{
    /** @return array{allowed:bool,matched_rule:?string} */
    public static function access(string $robots, string $agent, string $url): array
    {
        $groups = []; $agents = []; $rules = []; $hasRules = false;
        foreach (preg_split('/\R/', preg_replace('/^\xEF\xBB\xBF/', '', $robots)) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if (!preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m)) continue;
            $field = strtolower($m[1]); $value = trim($m[2]);
            if ($field === 'user-agent') {
                if ($hasRules) { $groups[] = [$agents, $rules]; $agents = []; $rules = []; $hasRules = false; }
                if ($value !== '') $agents[] = strtolower($value);
            } elseif ($agents && in_array($field, ['allow', 'disallow'], true)) {
                $hasRules = true;
                if ($value !== '' && $value[0] === '/') $rules[] = ['allow' => $field === 'allow', 'path' => $value];
            } elseif ($agents) $hasRules = true;
        }
        if ($agents) $groups[] = [$agents, $rules];
        $bestAgent = -1; $selected = [];
        foreach ($groups as [$names, $groupRules]) {
            $specificity = -1;
            foreach ($names as $name) if ($name === '*' || stripos($agent, $name) !== false) $specificity = max($specificity, $name === '*' ? 0 : strlen($name));
            if ($specificity > $bestAgent) { $bestAgent = $specificity; $selected = $groupRules; }
            elseif ($specificity >= 0 && $specificity === $bestAgent) $selected = array_merge($selected, $groupRules);
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        if (($query = parse_url($url, PHP_URL_QUERY)) !== null && $query !== false) $path .= '?' . $query;
        $path = self::octets($path); $bestLength = -1; $allowed = true; $matched = null;
        foreach ($selected as $rule) {
            $pattern = self::octets($rule['path']);
            $end = str_ends_with($pattern, '$');
            if ($end) $pattern = substr($pattern, 0, -1);
            $regex = '~^' . str_replace('\\*', '.*', preg_quote($pattern, '~')) . ($end ? '$' : '') . '~';
            $length = strlen(str_replace('*', '', $pattern));
            if (preg_match($regex, $path) && ($length > $bestLength || ($length === $bestLength && $rule['allow']))) {
                $bestLength = $length; $allowed = $rule['allow']; $matched = $rule['path'];
            }
        }
        return ['allowed' => $allowed, 'matched_rule' => $matched];
    }

    private static function octets(string $value): string
    {
        $value = preg_replace_callback('/%([0-9a-f]{2})/i', static function ($m) {
            $char = chr(hexdec($m[1]));
            return preg_match('/[a-z0-9._~-]/i', $char) ? $char : '%' . strtoupper($m[1]);
        }, $value);
        return preg_replace_callback('/[\x80-\xFF]/', static fn ($m) => sprintf('%%%02X', ord($m[0])), $value);
    }
}
