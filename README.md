# SilverStripe GPT Actions Module

_An MCP server for your SilverStripe site: ChatGPT, Claude and other assistants call the tools you give them._

The module has the endpoint, the protocol, the keys and the access levels, and knows nothing of what your site is about. You
write the tools, and a few lines of configuration.

* An MCP server ([Model Context Protocol](https://modelcontextprotocol.io), Streamable HTTP) on the official PHP SDK, `mcp/sdk`
* A base class for tools, with their arguments checked before they run
* Levels: read only, changes data, administrators only
* Members connect Claude or ChatGPT to their own account themselves (OAuth), signing in as they do on your site
* Keys managed in the CMS, read only unless you say otherwise, which can expire
* The older GET endpoints with an OpenAPI schema (`/gpt/openapi`) for a custom GPT

> ✅ Requires SilverStripe 6 and PHP 8.3

---

## 📦 Installation

```bash
composer require hudhaifas/silverstripe-gpt-actions
````

Composer asks whether to trust the plugin of `php-http/discovery`, which the SDK needs as a library only: answer no, or put
`"php-http/discovery": false` under `config.allow-plugins`.

Turn the MCP server on with a route, in your site's `_config`:

```yaml
---
Name: my-mcp
After: '*'
---
SilverStripe\Control\Director:
  rules:
    'mcp//$Action': 'GptActions\Controller\MCPController'
```

Then build the database:

```bash
vendor/bin/sake db:build --flush
```

---

## 🧠 Use Cases

This module is ideal for:

* Enabling GPTs to access domain-specific actions directly
* Exposing structured data and tools to AI models
* Creating secure and discoverable AI endpoints
* Tracking GPT usage analytics via GA4

---

## 🧩 Writing a tool

Extend `GptActions\Mcp\Tool`, whose comments list everything `describe()` may say:

```php
use GptActions\Mcp\Tool;
use GptActions\Mcp\ToolException;

class GetStampTool extends Tool
{
    public static function describe(): array
    {
        return [
            'name' => 'GetStamp',
            'readOnly' => true,
            'description' => 'One stamp of the collection, with its year and country.',
            'parameters' => [
                'ID' => ['type' => 'integer', 'required' => true, 'minimum' => 1],
            ],
        ];
    }

    public static function run(array $params)
    {
        $stamp = Stamp::get()->byID($params['ID']);
        if (!$stamp || !$stamp->canView()) {
            throw new ToolException('No such stamp, or you may not see it.');
        }

        return ['ID' => $stamp->ID, 'Title' => $stamp->Title, 'Year' => $stamp->Year];
    }
}
```

Register it, in the module or site the tool belongs to:

```yaml
GptActions\Util\GPTActionRegistry:
  available_actions:
    GetStamp: GetStampTool
```

### Who may do what

Access is checked in two places:

1. **The server, by the tool's level and the key.** A tool the key may not have is neither listed nor run:

   | The tool says | Who has it |
   | --- | --- |
   | `'readOnly' => true` | any valid key or connection |
   | anything else, or nothing | one whose Access is Write |
   | `'admin' => true` | as above, and only when it acts as an administrator (a connection, or a key with `run_as_key_owner`) |

   A read only key never changes data, not even an administrator's. A site can keep more tools for administrators with
   `GPTActionRegistry.admin_only`, a list of names.
2. **The tool, for the record it was asked for**, with `canView()` and `canEdit()`.

The server also checks the arguments against `parameters`, the same JSON Schema the assistant is given, before
`run()`. The person is told the text of a `ToolException`, a plain `Exception` or a validation error; any other failure is only
"The tool failed."

### Members who connect their own assistant

With two more routes a member adds your `/mcp` address in Claude or ChatGPT, signs in, and agrees:

```yaml
SilverStripe\Control\Director:
  rules:
    'oauth2//$Action': 'GptActions\Controller\OAuthController'
    '.well-known//$Action/$A/$B': 'GptActions\Controller\OAuthController'
```

Signing in is Silverstripe's own page (`Security/login`), so whatever your site has there works: email and password, Google,
Facebook, or one you add later. There is nothing to set up for it here. Signing in with another site needs
`SilverStripe\Control\Session.cookie_samesite: Lax`, as it does without this module.

The assistant then acts as that member, and the member disconnects it at `/oauth2/connections`. What they agree to is yours to
say:

```yaml
GptActions\Controller\OAuthController:
  access: ['Read', 'Write']           # what a member may allow; ['Read'] for a site that only reads
  policy_link: '/privacy'
  consent_options: ['MayMeasure']     # your own choices: tracking, cookies, anything
GptActions\Model\GPTKey:
  write_limit: 500                    # the changes a connection may make in an hour
  admin_write_limit: 1500
```

* **The hourly limit** counts calls of tools that change data. A tool that changes a record for each item of a list says so with
  `'counts' => 'Items'` in `describe()`, the name of that argument, and each item is counted. The module can't know of other
  records a call changes.
* **A choice of your own** is a Boolean column you add to `GPTKey` with an extension. It is a box the member ticks, never ticked
  for them, and can take back at `/oauth2/connections`. The module only keeps the answer: your code reads it, from
  `Grant::current()->key->MayMeasure`, before it does what it asked about.
* **The words** are in the language files, for you to replace: `Write_HELP` says what editing means on your site, and
  `MayMeasure` and `MayMeasure_HELP` are your own choice's, all under `GptActions\Controller\OAuthController`.
* **The look** is your theme's, inside the template of your sign in page. To change the page itself, copy
  `templates/GptActions/Controller/Layout/OAuthController_consent.ss` to your theme.

An extension of `OAuthController` may implement `onAfterLink($key)` and `onAfterUnlink($key)`.

---

## 🔌 The MCP server

* `POST /mcp` (or `/mcp/call`): the address to give the assistant, with a key as a Bearer token. It is for
  assistants' servers and programs: a request from a page in a browser is refused
* `GET /mcp/manifest`: the public list of tools, without the administrators' ones

```yaml
GptActions\Controller\MCPController:
  server_name: 'stamps'
  server_title: 'Stamp collectors'
  instructions: 'A catalogue of stamps. Titles are in the language of the country.'
  server_icons:
    - { src: 'themes/mine/images/icon.png', mimeType: 'image/png', sizes: ['512x512'] }
```

A call acts as no one, so tools see what any visitor sees. To act as the key's owner, with all their rights:

```yaml
GptActions\Security\GPTKeyAuthenticator:
  run_as_key_owner: true
```

Such a key stops working when its owner is deleted, and while Silverstripe wouldn't let the owner sign in: locked out after wrong
passwords, or refused by an extension's `canLogIn()`. A key made without an owner acts as no one.

An extension of `MCPController` may implement `onAfterMcpRequest()` to measure use.

### Try it

Make a key in the CMS, and ask with the official Inspector:

```bash
npx @modelcontextprotocol/inspector --cli https://yourdomain.com/mcp --transport http \
  --header "Authorization: Bearer YOUR_KEY" --method tools/call --tool-name GetStamp --tool-arg ID=1
```

---

## 🌐 Available Endpoints

### `GET /gpt/action/{ActionName}?param1=value1&...`

Invokes a specific action, as an anonymous visitor. Only tools with `'readOnly' => true` that aren't for administrators: a GET
never changes data, whatever the key. Example:

```
GET /gpt/action/GetEntityByID?EntityID=123
Authorization: Bearer YOUR_API_KEY
```

### `GET /gpt/openapi`

Returns a dynamic OpenAPI 3.1 JSON schema for the same actions.

---

## 🔐 API Key Authentication

Manage API keys from the CMS under the **GPT Keys** section.

Each key:

* Is a 64-character token, shown once when the key is created. Only a hash is stored, so a lost key is replaced, not recovered
* Can be linked to a `Member`
* Can expire and/or be deactivated
* Is read only, unless its Access is set to Write
* Acts as an anonymous visitor, or over MCP as its owner with `run_as_key_owner`

**Authentication Methods**:

* `Authorization: Bearer YOUR_KEY`
* `?key=YOUR_KEY`, off by default because a key in the URL is written to access logs and Referer headers. Turn it on only for connectors that cannot send a header:

```yaml
GptActions\Security\GPTKeyAuthenticator:
  allow_query_key: true
```

---

## ⚙️ SiteConfig Integration

To customize OpenAPI schema metadata and enable analytics, the module extends `SiteConfig` with:

| Field                       | Purpose                               |
| --------------------------- | ------------------------------------- |
| `GPTActionTitle`            | Appears in OpenAPI `info.title`       |
| `GPTActionDescription`      | Appears in OpenAPI `info.description` |
| `GPTAnalyticsMeasurementID` | GA4 Measurement ID                    |
| `GPTAnalyticsAPISecret`     | GA4 API Secret                        |

All can be set from the CMS Settings UI.

---

## 📈 GPT Usage Analytics (Optional)

If configured via `SiteConfig`, the module will send usage events to **Google Analytics 4 (GA4)** using the \[Measurement Protocol].

Tracked event: `gpt_action_called`

Event parameters:

| Param         | Example       | Description                  |
| ------------- | ------------- | ---------------------------- |
| `action_name` | GetEntityByID | Name of the called action    |
| `success`     | `true/false`  | Whether the action succeeded |

---

## 📋 Example OpenAPI Output

```json
{
  "openapi": "3.1.0",
  "info": {
    "title": "My Custom GPT",
    "description": "Custom actions exposed for GPT integration.",
    "version": "1.0.0"
  },
  "paths": {
    "/gpt/action/GetEntityByID": {
      "get": {
        "summary": "Retrieve an entity by ID.",
        "parameters": [
          {
            "name": "EntityID",
            "in": "query",
            "required": true,
            "schema": { "type": "integer" }
          }
        ]
      }
    }
  }
}
```

---

## 🧪 Testing Endpoints

```js
fetch('https://yourdomain.com/gpt/action/GetEntityByID?EntityID=123', {
  headers: {
    Authorization: 'Bearer YOUR_KEY'
  }
})
  .then(res => res.json())
  .then(console.log);
```

---

## 🤖 Creating a Custom GPT

You can easily create a ChatGPT plugin (Custom GPT) that consumes the OpenAPI spec exposed at `/gpt/openapi`.

👉 See [docs/CustomGPT.md](docs/CustomGPT.md) for a walkthrough on publishing your GPT on ChatGPT.com.

---

## 📜 License

MIT

---

## ✍️ Maintainer

Hudhaifa – [amlineage.com](https://amlineage.com)
