# REST routes in MuTMS plugins

MuTMS plugins add routes to the Moodle router (`<component>\route\api\*`, served under
`/api/rest/v2/<component>/`). They are internal endpoints for the plugin's own JavaScript, not a public
API. They can change or disappear in any release, together with the JavaScript that calls them.

Moodle's [REST style guide](https://moodledev.io/docs/guides/rest/style) is written for a stable
public API that third-party clients and code generators depend on. Most of its rules exist to protect
that contract. Our routes have no such contract, so we follow only the rules that matter for internal
endpoints and ignore the rest on purpose. Do not "fix" routes to match the style guide.

## What we follow

- **Base path and component**: routes live in `<component>\route\api\*`, the router adds
  `/api/rest/v2/<component>` itself.
- **Scope declaration**: every route method has `#[scopeset(...)]` or `#[unscoped_resource]`, core
  PHPUnit tests fail otherwise. Routes that use the session of the user declare
  `#[scopeset(new \tool_mulib\local\router\internal_scope())]`, see below.
- **HTTP semantics that browsers and proxies rely on**: `GET` never changes anything, so it is safe to
  repeat, prefetch and cache.
- **Session key**: `POST`, `PUT`, `PATCH` and `DELETE` requests authenticated by the session cookie must
  send the `X-Moodle-Sesskey` header, core rejects them otherwise (since Moodle 5.3.2). Core
  `Fetch.performPost()` and friends add it, plain `fetch()` calls must set it themselves. PHPUnit route
  tests pass `'X-Moodle-Sesskey' => sesskey()` in the headers of write requests.
- **Access control**: `requirelogin` on the route, plus `require_login()` with the course and activity
  and capability checks in the handler, as on any page.
- **Errors**: throw normal Moodle exceptions, the router formats them.

## Internal scope

The router accepts three kinds of authentication: the browser session cookie, personal access tokens
and OAuth2 tokens. Scopes are checked only for token requests, and `#[unscoped_resource]` means that a
token with any scope may call the route, for example a token that was granted only
`core_user:user:read` could export reports of its owner.

`tool_mulib\local\router\internal_scope` (`tool_mulib:internal`) closes this. The class is not in a
`route\scope` namespace, so core never offers it and no token can be granted it. Token requests get
`403 insufficientscope`, browser requests are not affected.

```php
use core\router\scope\scopeset;
use tool_mulib\local\router\internal_scope;

#[route(
    path: '/report/rows',
    method: ['POST'],
    requirelogin: new require_login(requirelogin: true, autologinguest: false),
)]
#[scopeset(new internal_scope())]
public function rows(ServerRequestInterface $request, ResponseInterface $response): payload_response {
```

`#[unscoped_resource]` is only for public routes with `cookies: false` that do not depend on the
user, such as `/date/datetime`. `tests/phpunit/route/scope_test.php` in tool_mulib checks routes of all
MuTMS plugins and fails on unscoped routes that use the session.

## What we ignore

- **Action paths.** Routes such as `/configure/add`, `/report/savedfilters/delete`, `/part/{partid}/move`
  or `/session/{sessionid}/end` are fine. Moving, reordering, ending or exporting something is an action;
  expressing it as a `PATCH` of some invented state only hides the verb in the request body. Widely used
  APIs (Stripe, GitHub, Google custom methods) use action endpoints too.
- **`POST` for reading.** Report rows, picker searches, autocomplete and date normalisation send
  structured JSON (constraints, report state, filters) that does not fit into a query string. Use `POST`
  when the request has a body, `GET` when a few simple parameters are enough.
- **camelCase.** JSON fields, query parameters and path parameters use the same lowercase names as
  the PHP code (`courseid`, `{partid}`), so there is no translation layer between PHP and JSON and
  nothing to get out of sync. The style guide itself mixes `pageSize` and `pagesize`.
- **Resource naming**: plural nouns, kebab-case collections, nesting depth limits.
- **Response envelopes**: no mandatory `items` and `pagination` wrappers, integer timestamps instead of ISO-8601
  dates, no RFC 9457 field error details. Each route returns what its JavaScript needs.
- **Statelessness.** Routes may use the user's session; most of them exist only for the browser UI.
- **Backward compatibility**: no versioning, no superset rules. Change the route and its JavaScript in
  the same commit.

## Testing

Route tests extend `\route_testcase` and live in `tests/phpunit/route/`. Use `process_api_request()` for
`api` routes and remember the session key header for write requests:

```php
$response = $this->process_api_request(
    'POST',
    '/report/rows',
    ['HTTP_ACCEPT' => 'application/json', 'Content-Type' => 'application/json', 'X-Moodle-Sesskey' => sesskey()],
    Utils::streamFor(json_encode($body)),
);
```
