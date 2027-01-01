<p align="center"><img src="src/icon.svg" width="90" height="90" alt=""></p>
<h1 align="center">Evergreen Variables for Craft CMS</h1>

Prices, phone numbers, interest rates and opening years end up in dozens of pages. When one changes, somebody has to find them all.

Evergreen Variables keeps each value in one place. Editors insert it into CKEditor and Plain Text fields with a button, and every page follows when the value changes. In CKEditor they see the actual value while they write.

![A rich text field with variables shown as highlighted values](docs/images/editor.png)

- [Requirements](#requirements)
- [Installation](#installation)
- [Creating variables](#creating-variables)
- [Using variables in content](#using-variables-in-content)
- [Templates](#templates)
- [GraphQL](#graphql)
- [Multiple sites](#multiple-sites)
- [Global sets and Singles](#global-sets-and-singles)
- [Coming from Rich Variables](#coming-from-rich-variables)
- [Permissions](#permissions)
- [Deleting variables and uninstalling](#deleting-variables-and-uninstalling)
- [Good to know](#good-to-know)
- [Support](#support)

## Requirements

- Craft CMS 5.10.0 or later
- PHP 8.2 or later
- CKEditor 5.9.0 or later, if you want to use variables in rich text

## Installation

Open **Plugin Store** in your control panel, search for “Evergreen Variables” and click **Install**. Or use Composer:

```bash
composer require smallhinge/craft-evergreen-variables
php craft plugin/install evergreen-variables
```

Then make the button available to your editors:

- **Rich text:** go to **Settings → Fields**, edit a CKEditor field and drag the **Insert variable** button `{·}` into its toolbar.
- **Plain text:** go to **Settings → Plugins → Evergreen Variables** and choose the Plain Text fields that should have the button.

## Creating variables

Go to **Variables** and click **New variable**.

| Type | Example | Output |
| --- | --- | --- |
| Text | `+1 555 0142` | +1 555 0142 |
| Number | `1234.5` | 1,234.5 on an English site, 1.234,5 on a German one |
| Date | `2027-06-30` | June 30, 2027, in the format and language you choose |
| Years since a date | `1998-04-01` | 28, and 29 from April 1, 2027 |
| Today’s date | | January 1, 2027, or just 2027 with the date format **Year only**, for copyright lines |

Any variable can also have:

- **Text before** and **Text after**, such as `$` or ` per month`
- **Link URL**, such as `tel:+15550142`, which lets editors insert the value as a link
- **Group**, which keeps related variables together

The text, and the text before and after, can mention other variables by their token, such as `From {var:basicPrice:value}`.

## Using variables in content

Click **Insert variable**, search, and pick one. In rich text the variable shows up as a highlighted value. Double-click it, or select it and press Enter, to edit the variable without leaving the page. Plain Text fields show the variable’s token instead.

What is stored is one of Craft’s own [reference tags](https://craftcms.com/docs/5.x/system/reference-tags.html), for example `{var:supportPhone:value}`, or `{var:supportPhone:link}` for the linked version. You can type or import these tags as well. Add a fallback for a missing variable like this: `{var:supportPhone:value||our support line}`.

The variable’s page lists the content that uses it.

## Templates

**CKEditor fields need no changes.** Their variables are resolved by Craft.

**Plain Text fields and titles** need the `variables` filter. It HTML-encodes the text and resolves the variables:

```twig
<p>{{ entry.summary|variables }}</p>
```

Outside HTML, such as in plain text emails or JSON, use `variablesText`. It returns plain text, which Twig encodes as usual:

```twig
<meta name="description" content="{{ entry.summary|variablesText }}">
```

If the field has several lines, add Craft’s `nl2br` filter as usual: `{{ entry.summary|variables|nl2br }}`.

Both filters resolve variables and the [global sets and Singles](#global-sets-and-singles) you have chosen, and leave all other reference tags as they are. That makes them safe for text that visitors have submitted.

You can also get a variable by its handle:

```twig
{% set phone = craft.evergreen.get('supportPhone') %}
{% if phone %}
  {{ phone.link }}      {# linked, if the variable has a link URL #}
  {{ phone.value }}     {# HTML-encoded value #}
  {{ phone.plainText }} {# plain text #}
  {{ phone.rawValue }}  {# the stored value, e.g. 1234.5 #}
{% endif %}
```

Craft’s `{% cache %}` tags are cleared when a variable that they contain changes. Variables that depend on the current date change when the cache expires.

## GraphQL

The `html`, `markdown` and `plainText` values of CKEditor fields are resolved. For Plain Text fields, add the `@variables` directive:

```graphql
{
  entries(section: "pages") {
    ... on page_Entry {
      summary @variables
      body { html }
    }
  }
}
```

`@variables` returns plain text. Use `@variables(html: true)` to get encoded HTML with links.

## Multiple sites

A variable has the same value on every site unless you turn on **Different value on each site**. Save the variable, then switch sites on its edit page to enter the other values. Either way, numbers and dates are formatted in each site’s language.

## Global sets and Singles

If you already keep company details in a global set or a Single, choose it in **Settings → Plugins → Evergreen Variables**. Its Plain Text, Number, Email, Dropdown and Link fields are then offered in the same list. They are inserted as Craft’s own reference tags, such as `{globalset:company:phone}`, and edited where they always were.

Craft outputs these field values without HTML-encoding them.

## Coming from Rich Variables

Rich Variables stored its values as `{globalset:…}` reference tags, which still work in Craft 5. Evergreen Variables shows those tags as values in CKEditor. Choose the same global set in the settings to let editors insert more of them.

## Permissions

Admins can do everything. For other users, turn on access to Evergreen Variables, and then:

- **Edit variables** allows changing existing variables.
- **Create variables** and **Delete variables** allow the rest.

Replacing a variable with its text when deleting it only changes content that the user is allowed to edit.

Everyone with access to the control panel can see and insert variables, because their values are public on your site.

## Deleting variables and uninstalling

If content still uses a variable, Craft asks what to do before deleting it. **Replace with the current text** writes the current value into the content, on all sites and in drafts. Links stay links in rich text, and become plain text elsewhere.

If other people have such a page open, ask them to save and close it first. As always in Craft, saving an older copy of a page overwrites the newer one.

Before you uninstall the plugin:

1. Back up your database.
2. Replace all variables with their current text:

   ```bash
   php craft evergreen-variables/tokens/flatten
   ```

3. Remove the `variables` and `variablesText` filters, the `@variables` directive and `craft.evergreen` from your templates and queries. Pages that still use them stop working once the plugin is gone.

Uninstalling deletes the variables, and installing the plugin again doesn’t bring them back. Content that still has tokens isn’t changed, but visitors will see the tokens.

To replace a single variable, add its handle. To list where variables are used, run `php craft evergreen-variables/tokens/usage`.

The replacement covers titles, CKEditor fields and Plain Text fields. Older revisions and entries in the trash keep their tokens. If thousands of pages use a variable, run the command before deleting it, as a web request may time out.

## Good to know

- A variable’s type can only be changed if the values on all sites fit the new type.
- If a variable mentions another one that gets replaced, and the text differs between sites, **Different value on each site** is turned on for it. You’ll see a message about that.
- Only `value` and `link` tokens can be replaced with text, not for example `{var:supportPhone:title}`.
- A value that contains one of Craft’s own reference tags, such as `{entry:5:title}`, is shown as it is. It can’t be replaced with its text, because Craft would then turn it into something else.
- A variable’s handle can’t be changed while content uses it.
- Craft’s search finds entries by the text stored in them, so searching for a variable’s value doesn’t find the pages that use it. The variable’s own page does.
- Only `value` and `link` are meant for tokens. Other attributes, such as `{var:supportPhone:rawValue}`, are output by Craft without HTML-encoding.
- New sites get the variables through Craft’s queue.
- The plugin doesn’t send any data anywhere.

## Support

Please [open an issue](https://github.com/GITHUB_ACCOUNT/craft-evergreen-variables/issues), and include your Craft, CKEditor and plugin versions.
