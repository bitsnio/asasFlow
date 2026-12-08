# AsasFlow Internal Architecture References

> Contributor and maintainer technical documentation for `bitsnio/asasflow`.
> These files live outside `docs/1.0/` and are **not** published to host applications by `php artisan asasflow:docs`.

## Documents

- [Multi-Tenancy & Multi-Site Architecture](./tenancy.md) — Single-DB and separate-DB strategies, `TenantContext`, `InitializeTenancy`, `BelongsToTenant`, generator integration, and cache/dropdown isolation.
- [Entity Scopes Architecture](./entity_scopes.md) — Polymorphic user-to-entity scoping (`asasflow_user_scopes`), `EntityScopeRegistry`, IDOR guards, `DB::table()->applyAsasFlowScopes()`, and cache key isolation.
