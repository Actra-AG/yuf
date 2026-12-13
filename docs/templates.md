# Templates

Templates are HTML files with `tst:` tags, rendered by the `TemplateEngine`. `Core` creates one engine per request; a
view gets it as `$this->context->templateEngine`, `HtmlDocument` renders the page with it. The engine compiles a
template to PHP once and keeps it in the cache directory (below `v<format version>/`, so an upgrade never runs old
compiled code).

## Syntax

- Inline tag: `{tst:text value='customer.name'}` (attribute values in single quotes).
- Element tag: `<tst:text value="customer.name"/>` or `<tst:for …>…</tst:for>` (attribute values in double quotes). A
  closing tag that does not match its opening tag is an error.
- Selector (attributes that name data): `a.b.c`. The first part is a key of the template data; each further part is an
  array key, a public property, a public getter (`getB()`, `isB()`, `hasB()`) or a public method without arguments.
- Text outside of tags is copied unchanged. PHP code in a template (`<?php`) is an error.

| Tag | Attributes | Output |
|:--|:--|:--|
| `text` | `value` | The value, escaped. |
| `if` / `else` | `compare`, `operator` (`eq` default, `ne`, `gt`, `ge`, `lt`, `le`, `in`), `against` | The block when the comparison is true, else the `else` block that directly follows `</tst:if>`. |
| `for` | `value`, `var` | The body for each item of an array or iterable; `var` is only visible inside. |
| `loadSubTpl` | `tplfile` (path or `{key}`) | Another template with the same data. |
| `lang` | `key`, `vars` (optional, an array) | The text of the `LocaleHandler`; `[NAME]` is replaced by `vars['name']` (escaped). |
| `snippet` | `name` | A file of the snippets directory: `.html` as template, other files as they are. |
| `print` | `var` | Debug output of a value, escaped. |
| `date` | `format` | The current date of the clock, in the `date()` format. |
| `options` | `options`, `selected` (optional) | `<option>` elements (`<optgroup>` for nested arrays). |

`if` compares explicitly: `against="null"` is true for `null`, `''`, `[]`, `false` and `0`; `against="true"` / `"false"`
test the truthiness; any other `against` is compared as string with strings, numbers and `Stringable` values;
`gt`/`ge`/`lt`/`le` need numbers (`addInt()`, `addFloat()` of `HtmlDataObject` and `HtmlReplacementCollection`;
numeric strings count as numbers) and throw a `TemplateException` otherwise.

```html
<tst:if compare="user.isAdmin" operator="eq" against="true">
    <p>{tst:lang key='welcomeAdmin'}</p>
</tst:if>
<tst:else>
    <p>{tst:text value='user.name'}</p>
</tst:else>
<tst:for value="items" var="item">
    <li>{tst:text value='item.label'}</li>
</tst:for>
<tst:snippet name="menu.html"/>
```

## Escaping

- `text`, `print`, `options` and the `vars` of `lang` escape every string, number and `Stringable` value with
  `htmlspecialchars()`.
- `addText()` / `HtmlText::fromText()` take plain text (escaped once), `addHtml()` / `HtmlText::fromHtml()` take HTML
  built by your own code and output it as it is. Never pass user data to `addHtml()`.
- Plain text with line breaks (e.g. a comment of a user): `HtmlText::fromTextWithLineBreaks(text: $comment)` escapes it
  and turns the line breaks into `<br>`; pass it with `addHtmlText()` (`HtmlReplacementCollection`, `HtmlDataObject`).
- HTML from an external source (e.g. product texts of an API): `HtmlText::fromSanitizedHtml(html: $html)` keeps only
  `p`, `br`, `ul`, `ol`, `li`, `strong`, `b`, `em`, `i`, `sub`, `sup` and tables (with `colspan`/`rowspan`). Other
  elements are unwrapped (their text is kept), `script`, `style`, `template`, `base`, `meta`, `noscript`, `noembed`,
  `noframes`, `xmp`, `plaintext` and `iframe` are removed with their content (and cannot be allowed), all other attributes are dropped. Pass your own allowlist with `allowedTags: ['a' => ['href'], 'p' => []]`;
  URL attributes (`href`, `src`, `data`, `longdesc`, every URL of `ping`, …) keep only http, https, mailto, tel and
  relative URLs. The tags `script`, `style`, `template`, `base`, `meta`, the attributes `style`, `srcdoc`,
  `http-equiv`, `archive` and event handlers (`on*`) cannot be allowed (exception).
  `HtmlSanitizer::sanitize()`
  returns the sanitized string (e.g. to store it); `HtmlSanitizer::isAllowedUrl(url: $url)` checks a single URL with
  the same rule (e.g. a link target entered in a form).
- HTML of a rich-text editor (e.g. Quill) with images: allow `srcset` (and `imagesrcset`) like any attribute
  (`'img' => ['src', 'srcset', 'alt']`); it is kept only if every candidate URL is allowed and every descriptor (`2x`,
  `640w`) is valid, and written back normalized (`/a.jpg 1x, /a@2x.jpg 2x`). `allowedUrlPrefixes: ['img' =>
  ['/images/']]` also restricts the URL attributes of a tag (`src`, every `srcset` candidate, `href`, …) to URLs that
  start with one of the prefixes (a root-relative path or an `https://host/` URL, each ending with `/`); others, e.g.
  external, protocol-relative (`//host/…`) or `data:` URLs, or paths with `..`, are dropped. Tags without an entry keep
  the scheme rule only.
- Language texts and non-`.html` snippets are output as they are.
- Escaping is for HTML text and quoted attributes. Values in `<script>` or `<style>`, URLs and unquoted attributes are
  not escaped for these contexts: use `data-*` attributes, or JSON of the view with
  `JsonUtils::convertToJsonForHtml()` (a value cannot close the `<script>` element), and build URLs in the view
  (`rawurlencode()` for path parts, `http_build_query()` for the query).
- `loadSubTpl tplfile="{key}"`: the path comes from the view, never from the request; a path that is no `.html` file
  below the base directory of the project (symbolic links resolved), a stream wrapper (`phar://`) or control
  characters throws.

## Snippets, pagination and tables

`HtmlSnippet` renders a snippet file with replacements; the engine is passed explicitly (there is no static accessor):

```php
$snippet = HtmlSnippet::createForCurrentView(route: $this->context->route, snippetName: 'menu');
$snippet->replacements->addText(identifier: 'title', text: $title);
$html = $snippet->render(templateEngine: $this->context->templateEngine);
```

- `Pagination::render()`, `TablePaginationRenderer::render()` and `TableFilter::render()` take `templateEngine:` the
  same way.
- A `DbResultTable` takes the engine in its constructor
  (`TableHelper::createDbResultTable(identifier:, db:, selectQuery:, templateEngine:, httpRequest:, session:)`). It
  reads sorting and page from the query string and remembers them in the session.
- A `TableFilter` (`new TableFilter(identifier:, httpRequest:, session:, csrfTokenSource:)`, the token source is
  `$this->context->formContext->csrfTokenSource`) takes the filter values from the posted data (with a valid CSRF
  token, if there is a token source) and remembers them in the session.
- Typed values in table columns: see [database.md](database.md).

### Table texts, CSV export and dates

- The texts a table creates itself ("no entries", the number of results) come from a `TableMessages`
  (`messages:` of `SmartTable`, `DbResultTable`, `TableHelper::createDbResultTable()`). The defaults are German;
  `TableMessages::english()`, `french()` and `italian()` have English, French and Italian texts. `[amount]` in
  `oneResult` and `numResults` is the amount, output in `<strong>`. The texts are plain text and encoded. The HTML
  templates of the table (`fullHtml`, `oddRowHtml`, …) are properties; the texts are not.
- A row (`TableItem`) holds scalars and `NULL` only; an array or object throws an `UnexpectedValueException` when the
  row is created. Render other values with a `CallbackColumn`.
- `DbResultTable::exportCsv(fileName: 'users.csv', clock: new SystemClock(),
  securityHeaderSettings: $this->context->securityHeaderSettings)` sends all rows of the table as CSV download and ends
  the script, with the filter and the sorting the user chose, but not paged. The first row has the labels of the columns (tags
  removed), then one row per result row with the values as the database delivers them in the order of the columns;
  `NULL` is an empty cell, so no cell moves. `ActionsColumn` and `CallbackColumn` have no data of their own and are
  left out, except a `CallbackColumn` with `exportValueFunction:` (gets the `DbRow`, returns a scalar or `NULL`, e.g.
  the name of a linked name: `fn(DbRow $row): string => $row->getString(column: 'name')`); every other column needs a
  column of its identifier in the query. The rows are read and written one by one
  and the temporary file is removed after the response. Call it before the table renders anything (e.g. for a request
  with `?export`); tests pass `responseSender:` (`RecordingResponseSender`) and read the file of the response.
- The label of a column and the title of a `NavigationItem` are an `HtmlText`: `HtmlText::fromText()` is escaped when
  rendered, `HtmlText::fromHtml()` is trusted HTML of the application. The CSV export writes the label as plain text.
- `ActionsColumn`: `[column]` in the target of the edit and delete link is replaced by the URL-encoded value, in an
  individual link (`linkHtml`) by the HTML-encoded value. A target must not start with a placeholder (an
  `InvalidArgumentException` at construction): a value could become the scheme of the URL.
- A stored sort column (session) is only used if it is a sortable column of the table; otherwise the default sorting
  applies. `TextFilterField` and `SearchQueryBuilder::createSqlFilters()` take column names (`name`, `table.name`,
  `` `table`.`name` ``), no SQL expressions.
- `DateColumn` writes `d.m.Y H:i:s` (`$format`). `useLocale(language: $language, dateStyle: DateStyleEnum::MEDIUM,
  timeStyle: DateStyleEnum::SHORT)` writes it the way the locale of the language does (`IntlDateFormatter`, e.g.
  `05.10.2026, 08:30` for `de_CH`); `DateStyleEnum::NONE` as time style gives the date only. Month names and the
  exact separators come from the ICU version of the server.

### Detail lists

`new DetailDataObject(name: HtmlText::fromText(text: 'Customer'), value: HtmlText::fromText(text: $name))` is one
label with a value for the template (`item.name`, `item.value`). Plain text is escaped, `HtmlText::fromHtml()` is
trusted HTML.

## Using the engine directly

Outside a view, with the `Core` at hand:

```php
$engine = $core->createTemplateEngine(localeHandler: $localeHandler);
$html = $engine->render(
    templateFile: $templateFile,
    data: new TemplateData(values: ['name' => $name]), // plain strings are escaped by the template
);
```

`TemplateData::fromReplacements($replacements)` takes an `HtmlReplacementCollection`. Errors are `TemplateException`s
with the template file and line.

A template file changed or deleted at runtime: call `$engine->removeCompiled(templateFile: $templateFile)` afterwards,
else its old compiled code is used where changes are not checked (`checkTemplateChanges`, see [setup.md](setup.md)).

## Own template tags

A project adds tags by implementing `TemplateTag` and passing them to `Core::prepareHttpResponse()`. Views, snippets,
tables and the error pages know them.

```php
final readonly class PriceTag implements TemplateTag
{
    public function getName(): string
    {
        return 'price';
    }

    public function render(TemplateTagContext $context, array $attributes, ?Closure $body): string
    {
        $amount = $context->resolve(selector: $context->requireAttribute(attributes: $attributes, name: 'value'));
        $text = number_format(num: (float) $context->text(value: $amount), decimals: 2, thousands_separator: "'");
        $html = $context->escape(value: $text . ' CHF');

        return $body === null ? $html : '<span class="price">' . $html . $body() . '</span>';
    }
}

$core->prepareHttpResponse(routeCollection: $routes, templateTags: [new PriceTag()]);
```

```html
{tst:price value='article.price'}
<tst:price value="article.price">(incl. VAT)</tst:price>
```

- `render()` returns HTML that is output as it is: the tag escapes. Use `$context->escape()` for every value that is
  not HTML; `$context->text()` gives a value as plain text for calculations and paths.
- `$attributes` are the strings as written in the template. Resolve a selector with `$context->resolve()`;
  `$context->requireAttribute()` throws a `TemplateException` for a missing attribute.
- `$body` renders the children of an element tag, `null` for inline tags and `<tst:price/>`.
- Dependencies come through the constructor; a tag must not use static state.
- The name of a built-in tag, of another own tag, `if`, `else` or `for` throws an `InvalidArgumentException` in
  `prepareHttpResponse()`.
