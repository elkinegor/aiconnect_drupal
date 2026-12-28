# AI Connect for Drupal

A Drupal module that adds the [AI Connect](https://github.com/tensorpass/aiconnect) chat to a site, as a block, and serves the site's published content to it as an MCP server. It does for Drupal what the AI Connect WordPress plugin does for WordPress: the chat answers each visitor on their own ChatGPT, Claude, Gemini or OpenRouter account, through AI Wallet or a sign in in the chat, and searches the site's pages before it answers.

![The AI Connect chat in a page of Drupal 11.5](docs/chat-on-drupal-11.jpg)

Drupal 10.3 or later, and 11.

## What it adds

| Part | What it does |
| --- | --- |
| Block **AI Connect chat** | Writes the `<aiconnect-chat>` element with the variant (popup, inline, panel, page), heading, launcher label, placeholder and instructions set in the block, the site key and Developer ID from the settings, the page's language (en, fr, he, ar or zh, else English), the MCP address and the sign in return page. Signed in users get a hash of their user ID as `visitor`, and an anonymous visitor an empty one, so after a sign out the next person in that tab starts with an empty chat. |
| `POST /aiconnect/mcp` | A stateless MCP server (JSON-RPC over HTTP, protocol 2025-03-26 to 2025-11-25) with two tools. `search_nodes` finds published nodes whose title or text fields hold every word of the query, and, when none does, those that hold the most of them; a text longer than 8,000 characters also gives `passage` and `passage_start`. `get_node` reads one node, in parts of 8,000 characters with `next_start` for a longer one. A GET or DELETE gets 405. |
| `/aiconnect/sign-in` | The return page of the chat's OpenRouter and TensorPass sign ins, a bare page that loads `aiconnect-callback.js`. |
| `/admin/config/services/aiconnect` | The TensorPass site key, the Developer ID and the folder the scripts load from. |

The tools read the site as an anonymous visitor: a node is listed only when it is published and an anonymous user may view it, and its text is the node rendered in its full view mode while the request runs as that user. So a draft, a node behind a role or a field a module hides from visitors stays out of the chat, whoever sends the request.

The route keeps no rate limit, as the WordPress plugin's does: a site that wants one sets it at the host, on `/aiconnect/mcp`.

## Install

```bash
composer config repositories.aiconnect vcs https://github.com/elkinegor/aiconnect_drupal
composer require elkinegor/aiconnect_drupal:dev-main
drush en aiconnect
```

1. Under **Configuration → Web services → AI Connect**, give the site key from https://plan.tensorpass.app/sites.
2. Under **Structure → Block layout**, place the block **AI Connect chat** in a region and pick its variant.

The scripts load from jsDelivr. A site whose visitors cannot reach jsDelivr, or that serves every script itself, copies the `dist/` folder of one release of the npm package `@tensorpass/aiconnect-elements` to a public folder and gives its address in the settings.

## Check the MCP endpoint

```bash
curl -i https://example.com/aiconnect/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

The answer is HTTP 200 with `search_nodes` and `get_node` under `result.tools`.

## Tested

On Drupal 11.5.1 with PHP 8.5 in the `drupal:11-apache` Docker image, with a published page, an unpublished page and a page of about 16,000 characters:

- `initialize`, `tools/list`, a notification (202), a GET (405) and a malformed request (400);
- `search_nodes` finds a page by all words and, failing that, by most of them, never lists the unpublished page, and gives the passage of the long page around the words;
- `get_node` refuses the unpublished page and reads the long page from `start` 8,000;
- the block renders the chat on a page with the scripts served from the site, as in the screenshot above.

An answer from a model was not tested, since it needs an AI account in AI Wallet or OpenRouter.

## AI models

Claude Opus 5.5 wrote the code with me, from the WordPress plugin as the reference. I reviewed it and ran the tests above.

## License

GPL-2.0-or-later, as Drupal. See `NOTICE` for the parts that follow the Apache-2.0 WordPress plugin of AI Connect.
