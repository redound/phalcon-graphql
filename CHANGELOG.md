# Changelog

## [9.0.2] - 2026-12-29

### Security

- API-07: the GraphQL HTTP response now uses the public message and status
  registered in `ErrorHelper`. Unregistered errors return HTTP 500 with
  `Internal server error`. The `data`, `errors`, code and public metadata
  fields retain their existing structure.
- Register client-facing HTTP messages with `ErrorHelper::error()` and keep
  internal diagnostics in redacted application logs. This change applies to
  `Response::setErrorContent()`. GraphQL execution errors formatted by the
  dispatcher are unchanged.
- Require `redound/phalcon-api ^7.0.1` so the API HTTP response also includes
  the API-07 fix.

## [9.0.1] - 2026-10-15

### Changed

- Require `redound/phalcon-api ^7.0.0` instead of `^6.0.0` to use its route
  authorization, session reset and JWT authentication security mitigations.
- Allow an explicitly configured `TokenParserInterface` to be passed to
  `PhalconGraphQL\Di\FactoryDefault`; it is forwarded to the API container.
- Add integration checks for authenticated GraphQL access and identity reset
  when requests reuse the same DI container.

### Migration from 9.0.0

Applications upgrading from 9.0.0 must migrate the API 6 authentication
configuration to API 7. The GraphQL input and field policy requirements introduced
in 9.0.0 continue to apply.

#### Upgrading to phalcon-api 7

This release requires phalcon-api 7. Applications upgrading from API 6 must
update their authentication configuration as part of the GraphQL migration.

When using JWT authentication, install `firebase/php-jwt ^7.2.1` and configure a
strong signing key, issuer and audience explicitly. Pass the configured parser to
the GraphQL DI container, or register `tokenParser` before authentication services
are resolved:

```php
use PhalconApi\Auth\TokenParsers\JWTTokenParser;
use PhalconGraphQL\Di\FactoryDefault;

$parser = new JWTTokenParser(
    secret: getenv('API_JWT_SECRET') ?: '',
    algorithm: JWTTokenParser::ALGORITHM_HS256,
    audience: getenv('API_JWT_AUDIENCE') ?: '',
    issuer: getenv('API_JWT_ISSUER') ?: ''
);
$di = new FactoryDefault($parser);
```

Custom token parsers remain supported; JWT is not a required dependency of this
library. An unconfigured token parser fails when resolved. Never restore the old
default signing key as a fallback.

API 7 changes the JWT claims: `iss` identifies the configured issuer, `aud` the
intended API, and `account_type` the internal account type. Update token producers,
invalidate legacy tokens and require users to authenticate again. In applications
that use API route permissions as well, migrate direct path/name ACL grants to
collection permission declarations and rebuild the ACL at initialization.

Use `AuthenticationMiddleware` before GraphQL dispatch on every request, or
explicitly reset and authenticate the API manager per request. The GraphQL
dispatcher does not run the API authentication middleware itself. Missing or
invalid credentials must not retain the previous user's session when services
are reused.

See the [phalcon-api 7.0.0 migration guide](https://github.com/redound/phalcon-api/blob/v7.0.0/CHANGELOG.md#migration-from-6x)
for the complete configuration, key strength and permission requirements.

### Validation

All 60 security checks passed with the published phalcon-api 7.0.0, PHP 8.4.26,
Phalcon 5.22.1, and both graphql-php 15.32.3 and 15.38.1. The additional integration
checks cover explicit token parser configuration, authenticated GraphQL access,
and identity reset between requests with missing or invalid credentials.

The remaining GraphQL mitigations and PHP 8.4 deprecation notices documented for
9.0.0 still apply. API 7 also requires projects to configure and deploy its
authentication policies; updating the dependency alone does not migrate them.

## [9.0.0] - 2026-10-15

This major release contains high-priority security mitigations and requires
migration of using applications. Deploy application policies and updated
dependency lockfiles together with the library.

### Security fixes

- Remove model data, submitted input and raw model validation messages from
  standard mutation errors. Keep exception extras available only as explicit
  internal diagnostics.
- Bind mutation IDs to primary-key lookups instead of interpreting them as PHQL
  conditions. Support mapped string keys and reject unsupported keys safely.
- Use the dispatch DI for authorization, handlers, resolvers and mutation models.
  Clear resolver and handler caches between dispatches.
- Reject unsupported ACL plugin registration and deny resolution when application
  field definitions or authorization context are missing.
- Require explicit generated input fields and writable mutation properties to
  prevent unintended assignment of model properties.
- Raise the minimum `webonyx/graphql-php` version to `15.32.3`.

### Added

- `ModelInputObjectType::only()` and `ModelField::writableFields()` for explicit
  mutation input policies.
- `ExecutionPluginInterface` for plugins that need the current dispatch DI, and
  `SchemaPluginInterface` for plugins restricted to schema registration.
- `Exception::getDiagnosticInfo()` for internal diagnostics.
- An isolated security regression suite, available as `composer test:security`.

### Migration from 8.x

#### Authorization context and plugin registration

Register `AclAuthorizationPlugin` once using `Schema::plugin()`. Registration on a
field, object, union, collection or group now throws a configuration exception.
Keep field/object grants and denies on their definitions.

Call `$dispatcher->setDI($requestDi)` explicitly. The ACL, user service, handlers,
resolvers and mutation model lookups use that container. Set up the schema ACL in
every execution container using `AclAuthorizationPlugin::mountSchema($schema,
$requestDi)` when it differs from the build container. Missing services deny
access; no global DI fallback is used for authorization. Resolver/handler caches
are cleared between dispatches. Authentication services must still reset their
identity between requests in the application/phalcon-api.

Existing plugins keep their `beforeResolve()` signature. Plugins that need the
execution DI implement `ExecutionPluginInterface::beforeResolveWithContext()`;
the dispatcher calls this method instead of `beforeResolve()`. Subclasses of the
ACL plugin that previously overrode `beforeResolve()` must migrate their custom
authorization to the new method and call its parent. `SchemaPluginInterface`
marks plugins that can only be registered on a schema.

Missing application field definitions now deny resolution. GraphQL metadata uses
its own native resolvers. Build the definition schema and executable schema
together; custom native GraphQL resolvers remain responsible for authorization.

#### Explicit mutation inputs

Generated model inputs require `only()` with mapped property names, or explicit
`InputField` definitions. An unconfigured generated input fails during schema
building. New database columns are never added to inputs without an explicit
choice. Existing `exclude()` calls alone are insufficient.

Standard create/update mutations also require `writableFields()`. Its array lists
all accepted client input properties, including the primary key for updates.
Unlisted properties reject the entire mutation before assignment. Omission denies
standard create/update mutations. Reading an output field and writing an input
property are separate permissions.

```php
$schema->inputObject(ModelInputObjectType::create(Record::class)->only(['name']));
$schema->inputObject(ModelInputObjectType::update(Record::class)->only(['id', 'name']));

$mutation->field((new CreateModelField(Record::class))->writableFields(['name']));
$mutation->field((new UpdateModelField(Record::class))->writableFields(['id', 'name']));
```

A request-specific callback can return the allowed properties for a role. It is
called with `($item, $data, $args, $field, $requestDi)`; `$item` is null for create.
Return `[]` to reject nonempty input, or null to reject all input.

```php
$field->writableFields(function ($item, $data, $args, $field, $requestDi) {
    return $requestDi->get('userService')->getRole() === 'admin'
        ? ['id', 'name', 'isAdmin']
        : ['id', 'name'];
});
```

Assign tenant/owner values server-side in assignment hooks. Input policies inspect
client data before server-side transformations; review those transformations and
custom mutation implementations separately. Handlers/resolvers can override
`_inputAllowed($item, array $data, array $args, Field $field)` for application
policies, preferably retaining the parent whitelist check.

#### Record and tenant authorization

The library cannot infer ownership or tenant rules. Field ACL and writable input
lists do not grant record access. Applications must implement `_createAllowed()`,
`_updateAllowed()`, `_deleteAllowed()`, `_findAllowed()`, `_allAllowed()` and
`_relationAllowed()` as applicable. Their default record behavior remains
permissive. For example, an application handler can enforce ownership:

```php
protected function _updateAllowed($item, array $data, array $args, Field $field)
{
    return $item->ownerId == $this->getDI()->get('currentOwnerId');
}

protected function _deleteAllowed($item, array $args, Field $field)
{
    return $item->ownerId == $this->getDI()->get('currentOwnerId');
}
```

Apply the same policy to reads, lists, relations and counts using bound query
restrictions in `_modifyQuery()`, `_modifyAllQuery()`, `_modifyFindQuery()` and
`_modifyRelationOptions()`, as applicable. Relation counts also need a scoped
implementation; the default relation count is not tenant-aware. Scope mutation
lookups when existence itself is confidential. Verify with at least two owners
and tenants, including counts and related records. The regression suite contains
an ownership handler example for update/delete; it does not certify application
policies.

#### Model keys and errors

Standard mutations support one primary key, including string keys and column
maps. Every lookup binds the ID as a value. Numeric keys reject nonnumeric strings
before execution, avoiding database coercion. Missing/composite keys or unsupported
mapped key identifiers fail closed; implement a separate bound lookup and result
handling for models requiring other key forms. Create validates key support
before database writes.

Standard mutation errors expose fixed messages and codes, without input, full
models or raw model validation messages. `Exception::getUserInfo()` contains only
the code and category. Constructor extras are available through
`getDiagnosticInfo()` for internal handling and are not serialized by the GraphQL
or HTTP error formatters. Redact diagnostics before logging. Custom public
validation errors must use explicitly reviewed messages; exception messages are
still client-visible. Never enable debug output for untrusted production users.

#### Dependencies and tests

The minimum `webonyx/graphql-php` version is now `15.32.3`, covering the
[parser recursion advisory](https://github.com/webonyx/graphql-php/security/advisories/GHSA-r7cg-qjjm-xhqq)
and preceding validation advisories. Audit each application's actual lockfile.
The obsolete direct JWT v5 suggestion was removed; JWT configuration and
authentication fixes belong to phalcon-api and still require separate work.

With PHP 8.4+, Phalcon and PDO SQLite installed, resolve the current dependencies
and run the isolated in-memory regression suite:

```sh
composer update
composer test:security
composer audit --locked
```

`composer.lock` is intentionally ignored by this library. Old local vendor/lock
files must be refreshed. Tests can use another Composer runtime through
`GRAPHQL_TEST_AUTOLOAD=/absolute/path/to/vendor/autoload.php`. The tests use only
temporary SQLite databases and make no external application changes.

Validated on PHP 8.4.26 / Phalcon 5.22.1 with graphql-php 15.32.3 and 15.38.1:
56 regression checks per version, PHP syntax checks and isolated dependency
audits. Applications must validate their own supported runtime combinations.

### Known limitations

Filter/sort/search policies, union ACL semantics, complete schema immutability,
introspection policy and application authentication rollout remain separate
mitigations and are not fully addressed by this release.

The existing scalar types and several `ModelCollection` methods still emit PHP
8.4 implicit-nullability deprecation notices. They do not fail the regression
suite or syntax checks; applications must keep PHP diagnostic output out of
public production responses.

[9.0.2]: https://github.com/redound/phalcon-graphql/compare/v9.0.1...v9.0.2
[9.0.1]: https://github.com/redound/phalcon-graphql/compare/v9.0.0...v9.0.1
[9.0.0]: https://github.com/redound/phalcon-graphql/compare/v8.0.2...v9.0.0
