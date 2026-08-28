<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Tracking;

/**
 * Maps a User-Agent string to a known AI agent name, or null.
 *
 * Attribution is by declared user-agent only — an estimate by nature (agents
 * that spoof browser UAs are invisible to it), and every surface that shows
 * these numbers says so. The token list matches the BOT-01 crawler list of
 * the readiness scanner plus agent-mode/user-triggered fetchers that do not
 * crawl but do shop.
 */
class AgentDetector
{
    /**
     * Ordered: more specific tokens before their prefixes (OAI-SearchBot
     * before GPTBot is unnecessary, but ChatGPT-User must come before none —
     * matching is substring, case-insensitive, first hit wins).
     *
     * The list is compiled in and updated with a module release — there is no
     * runtime fetch of any kind.
     */
    public const AGENTS = [
        'OAI-SearchBot' => 'OAI-SearchBot',
        'ChatGPT-User' => 'ChatGPT-User',
        'GPTBot' => 'GPTBot',
        'Claude-User' => 'Claude-User',
        'Claude-SearchBot' => 'Claude-SearchBot',
        'ClaudeBot' => 'ClaudeBot',
        'anthropic-ai' => 'ClaudeBot',
        'Perplexity-User' => 'Perplexity-User',
        'PerplexityBot' => 'PerplexityBot',
        'Google-Extended' => 'Google-Extended',
        'Applebot-Extended' => 'Applebot-Extended',
        'Amazonbot' => 'Amazonbot',
        'meta-externalagent' => 'Meta-ExternalAgent',
        'Bytespider' => 'Bytespider',
        'CCBot' => 'CCBot',
        'bingbot' => 'Bingbot',
    ];

    /**
     * Detect.
     *
     * @param ?string $userAgent
     * @return ?string
     */
    public function detect(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }
        foreach (self::AGENTS as $token => $name) {
            if (stripos($userAgent, $token) !== false) {
                return $name;
            }
        }

        return null;
    }
}
