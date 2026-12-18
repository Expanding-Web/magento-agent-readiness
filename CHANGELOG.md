# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/).

## [1.0.1] — 2026-12-18

Adobe Commerce Marketplace release. No change to the checks or the counter.

### Changed

- The dashboard's one link to the paid Agentic Commerce Suite, and the links in
  the README, now point at the Suite's Adobe Commerce Marketplace listing
  instead of expandingweb.com (Marketplace rule: no purchases directed off the
  Marketplace). A unit test keeps the link on the Marketplace host.
- `composer.json` `homepage` points at the GitHub repository.
- Scanner User-Agent reports `ExpandingWebAgentReadiness/1.0.1`.

## [1.0.0] — 2026-08-28

First open release. The free tier of the Agentic Commerce Suite, extracted
into a standalone MIT-licensed module.

### Added

- **Readiness scanner in admin** — the eight public agent-readiness checks
  (UCP-01, MCP-01, BOT-01, AGENT-01, CRAWL-01, LLMS-01, FEED-01, SCHEMA-01),
  same ids, semantics and verdict language as the public scanner on
  expandingweb.com, run in-process by the store's own server against its own
  base URL. Daily cron (`expw_readiness_scan`) plus a *Run scan now* button.
  `Model/Scanner/Scanner.php` is a generated port of the upstream scanner at
  revision `ce1c67d5e1130381` (see `bin/port-scanner.php`).
- **AI agent traffic counter** — storefront requests attributed to known AI
  agent user-agents (GPTBot, OAI-SearchBot, ChatGPT-User, ClaudeBot,
  Claude-User, PerplexityBot, …) as daily aggregates in
  `expw_readiness_daily`, per store view, shown over 7/30/90-day windows with a
  14-day sparkline. Labelled an estimate and a floor everywhere it appears.
- **Dashboard** under Marketing → AI Agent Readiness: score gauge, per-check
  verdicts with folded technical details, traffic cards.
- **Configuration** under Stores → Configuration → ExpandingWeb → AI Agent
  Readiness: counting on/off, retention, cron scan on/off, TLS verification.
- **No outbound calls** beyond the self-scan of the store's own URLs: the
  agent token list is compiled in and updated with a module release.
- **Uninstall** drops both tables and every `expw_readiness/*` config value.

