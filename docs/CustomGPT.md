## 🤖 How to Create a Custom GPT on ChatGPT.com

You can create a custom GPT that integrates with your SilverStripe site using the actions exposed by this module.

### ✅ Prerequisites

* Your SilverStripe site must be **publicly accessible** over HTTPS.
* You must have at least one action available under `/gpt/action/{ActionName}`.
* You must expose a valid OpenAPI file at `/gpt/openapi`.

---

### 🧭 Step-by-Step Instructions

1. **Generate API Key**

    * Go to `https://yourdomain.com/admin/gpt-keys`
    * Generate API Key

2. **Visit the GPTs page**
   Go to [https://chat.openai.com/gpts](https://chat.openai.com/gpts)

3. **Click “Create a GPT”**

4. **Click “Configure”**

    * Choose a meaningful name
    * Add helpful instructions like:

      > "You are a custom assistant connected to an external API. Use the provided actions to answer questions."

5. **Click “Create new action”**

6. **Configure Authentication**

    * Click the gear icon, set:

      ```
      Type: API Key (Bearer)
      Key: Authorization
      Value: Bearer [YOUR_API_KEY Generated from GPT Keys Admin menu
      ```

5. **Import from URL**

    * Click **“Import from URL”**
    * Enter the URL to your site's OpenAPI endpoint:

      ```
      https://yourdomain.com/gpt/openapi
      ```

7**Test your action**

    * After import, click the “Test” button beside one of the actions to confirm it's working.

9. **Save and Publish**

    * Once verified, click “Save” then “Publish” to make your GPT available for use.

---

### 🔒 Notes

* GPTs will **only invoke your API** when a user prompt maps to a defined action.
* The schema from each action’s `describe()` method helps GPT understand how to construct the call and display results.
