# SilverStripe GPT Actions Module

_Expose your custom server-side logic to GPTs and AI clients via secure, structured endpoints._

The **silverstripe-gpt-actions** module allows you to define and expose server-side actions through a secure HTTP interface for integration with custom GPTs (ChatGPT plugins) or other AI tools.

It supports:

* Custom GET endpoints per action
* OpenAPI schema generation (`/gpt/openapi`) for easy GPT integration
* Secure access using expirable API keys
* CMS management of API keys
* Google Analytics 4 (GA4) usage tracking (optional)
* Developer-friendly action registration and manifest system

> ✅ Requires SilverStripe 4.10+ or 5.x

---

## 📦 Installation

```bash
composer require hudhaifas/silverstripe-gpt-actions
````

Enable the module in your SilverStripe project, then run:

```bash
vendor/bin/sake dev/build flush=1
```

---

## 🧠 Use Cases

This module is ideal for:

* Enabling GPTs to access domain-specific actions directly
* Exposing structured data and tools to AI models
* Creating secure and discoverable AI endpoints
* Tracking GPT usage analytics via GA4

---

## 🧩 Defining Actions

Create a PHP class implementing a `run()` static function and a `describe()` static method:

```php
namespace MyApp\GPTActions;

use Exception;

class GetEntityByIDAction {
    public static function run(array $parameters) {
        if (!isset($parameters['EntityID'])) {
            throw new Exception("Missing parameter: EntityID");
        }
        
        $entity = MyEntity::get_by_id($parameters['EntityID']);

        return [
            'ID' => $entity->ID,
            'Name' => $entity->Name,
            'Details' => $entity->Details
        ];
    }

    public static function describe(): array {
        return [
            'name' => 'GetEntityByID',
            'description' => 'Retrieve an entity by its unique ID.',
            'parameters' => [
                'EntityID' => [
                    'type' => 'integer',
                    'required' => true,
                    'description' => 'The numeric ID of the entity'
                ],
            ],
        ];
    }
}
```

> The `describe()` method is used to auto-generate OpenAPI documentation.

---

## ⚙️ Registering Actions

Register actions in your YAML config (e.g., `app/_config/gpt-actions.yml`):

```yaml
GptActions\Util\GPTActionRegistry:
  available_actions:
    GetEntityByID: MyApp\GPTActions\GetEntityByIDAction
    SearchEntities: MyApp\GPTActions\SearchEntitiesAction
```

---

## 🌐 Available Endpoints

### `GET /gpt/action/{ActionName}?param1=value1&...`

Invokes a specific action. Example:

```
GET /gpt/action/GetEntityByID?EntityID=123
Authorization: Bearer YOUR_API_KEY
```

### `GET /gpt/openapi`

Returns a dynamic OpenAPI 3.1 JSON schema for all registered actions.

---

## 🔐 API Key Authentication

Manage API keys from the CMS under the **GPT Keys** section.

Each key:

* Is a 64-character token
* Can be linked to a `Member`
* Can expire and/or be deactivated
* Inherits the same **permissions and access scope as the linked `Member`**

**Authentication Methods**:

* ✅ Recommended:
  `Authorization: Bearer YOUR_KEY`
* 🧪 Testing only:
  `?key=YOUR_KEY`

---

## 🛡️ Request Authentication

The module uses the `GPTAuthenticator` class to validate incoming requests.

Internally, each request to `/gpt/*` is authenticated via the controller’s `init()` method:

```php
if (!GPTAuthenticator::authenticate($this->getRequest())) {
    return $this->httpError(401, 'Unauthorized GPT access');
}
```

You may reuse the `GPTAuthenticator::authenticate()` method anywhere in your project.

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

---

## 🔌 MCP server (`/mcp/call`)

The same registered actions are served as MCP tools (Streamable HTTP, protocol 2025-06-18; 2025-03-26 also accepted):

* `POST /mcp/call`: JSON-RPC 2.0. `initialize` and `ping` are open; `tools/list` and `tools/call` need a GPT key.
* `GET /mcp/manifest`: the tool list, public for discovery.
* The key is sent as `Authorization: Bearer <key>`, or `?key=` for clients that cannot send headers (the key then appears in logs, so use a dedicated, revocable key).

Tools are the actions in `GptActions\Util\GPTActionRegistry.available_actions`. An action is treated as read-only
unless its `describe()` returns `'readOnly' => false`; clients skip confirmation prompts for read-only tools, so any
action that changes data must declare it.

By default every authenticated call runs as an anonymous visitor (the key proves who may call, not what they may
see). An action that needs a real Member's permissions, such as editing content, can opt in per project:

```yaml
GptActions\Security\GPTKeyAuthenticator:
  run_as_key_owner: true
```

and the key's Owner becomes the current Member. Make that Member a dedicated account with minimal rights.

```yaml
GptActions\Controller\MCPController:
  server_name: 'My MCP Server'
```

Tests (no Silverstripe needed): `php tests/Mcp/run.php`.
