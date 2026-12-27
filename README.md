# SilverStripe GPT Actions Module

_An MCP server for your SilverStripe site: ChatGPT, Claude and other assistants call the tools you give them._

The module has the endpoint, the protocol, the keys and the access levels, and knows nothing of what your site is about. You
write the tools, and a few lines of configuration.

* An MCP server ([Model Context Protocol](https://modelcontextprotocol.io), Streamable HTTP) on the official PHP SDK, `mcp/sdk`
* A base class for tools, with their arguments checked before they run
* Levels: read only, changes data, administrators only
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
   | `'readOnly' => true` | any valid key |
   | anything else, or nothing | a key whose Access is "Read and change" |
   | `'admin' => true` | as above, and only when the key acts as an administrator (`run_as_key_owner`) |

   A read only key never changes data, not even an administrator's. A site can keep more tools for administrators with
   `GPTActionRegistry.admin_only`, a list of names.
2. **The tool, for the record it was asked for**, with `canView()` and `canEdit()`.

The server also checks the arguments against `parameters`, the same JSON Schema the assistant is given, before `run()`. The person is told the text of a `ToolException`, a plain
`Exception` or a validation error; any other failure is only "The tool failed."

---

## 🔌 The MCP server

* `POST /mcp` (or `/mcp/call`): the address to give the assistant, with a key as a Bearer token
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

Set Silverstripe's own `SS_ALLOWED_HOSTS` to your site's addresses, as for any site, so it answers no other host name. Until
it is set, a request that comes from a browser page is refused; assistants aren't affected.

An extension of `MCPController` may implement `onAfterMcpRequest()` to measure use. For another kind of credential, replace
`GPTKeyAuthenticator` through the Injector: its `grantFor()` says who a request acts for and whether it may change data.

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
* Is read only, unless its Access is set to "Read and change"
* Acts as an anonymous visitor, or over MCP as its owner with `run_as_key_owner`

**Authentication Methods**:

* `Authorization: Bearer YOUR_KEY`
* `?key=YOUR_KEY`, off by default because a key in the URL is written to access logs and Referer headers. Turn it on only for connectors that cannot send a header:

```yaml
GptActions\Security\GPTKeyAuthenticator:
  allow_query_key: true
```

---

## 🛡️ Request Authentication

The module uses the `GPTKeyAuthenticator` class to validate incoming requests.

To take the same keys in a controller of your own, with the same checks of level and arguments:

```php
$grant = GPTKeyAuthenticator::singleton()->grantFor($this->getRequest());
if (!$grant) {
    return $this->httpError(401);
}
$tool = GPTActionRegistry::toolsFor($grant)['GetStamp'] ?? null;
if (!$tool) {
    return $this->httpError(403); // not for this key
}
$result = $grant->act(fn() => $tool->checkAndRun(['ID' => 1]));
```

`GPTKeyAuthenticator::authenticate()` is the older way. It knows nothing of levels, and is kept for code that already calls it.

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
