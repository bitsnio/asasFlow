<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;

it('excludes edit-restricted fields from edit schema, required, model, and edit validation rules while keeping them on create', function () {
    $schema = new SchemaDefinition([
        'operations' => [
            'edit' => [
                'exclude' => ['password'],
                'readonly' => ['email'],
            ],
            'create' => [
                'exclude' => ['status'],
            ],
        ],
        'schema' => [
            'title' => 'Users',
            'type' => 'object',
            'required' => ['firstName', 'email', 'password', 'status'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'format' => 'email'],
                'password' => ['type' => 'password', 'minLength' => 8],
                'status' => ['type' => 'string', 'enum' => ['active', 'inactive']],
            ],
        ],
        'model' => [
            'firstName' => '',
            'email' => '',
            'password' => '',
            'status' => 'active',
        ],
    ]);

    expect($schema->hasModeRestrictions())->toBeTrue()
        ->and($schema->excludedFields('edit'))->toBe(['password'])
        ->and($schema->readonlyFields('edit'))->toBe(['email'])
        ->and($schema->excludedFields('create'))->toBe(['status'])
        ->and($schema->unknownOperationFields())->toBe([]);

    // Edit projection
    $edit = $schema->projectForMode('edit', [
        'firstName' => 'Jane',
        'email' => 'jane@example.com',
        'password' => 'secret123',
        'status' => 'active',
    ]);

    expect($edit['schema']['properties'])->not->toHaveKey('password')
        ->and($edit['schema']['properties'])->toHaveKeys(['firstName', 'email', 'status'])
        ->and($edit['schema']['properties']['email']['readOnly'])->toBeTrue()
        ->and($edit['schema']['required'])->toBe(['firstName', 'status'])
        ->and($edit['model'])->not->toHaveKey('password')
        ->and($edit['model'])->toBe([
            'firstName' => 'Jane',
            'email' => 'jane@example.com',
            'status' => 'active',
        ]);

    // Create projection
    $create = $schema->projectForMode('create');

    expect($create['schema']['properties'])->not->toHaveKey('status')
        ->and($create['schema']['properties'])->toHaveKeys(['firstName', 'email', 'password'])
        ->and($create['schema']['properties']['email'])->not->toHaveKey('readOnly')
        ->and($create['schema']['required'])->toBe(['firstName', 'email', 'password'])
        ->and($create['model'])->not->toHaveKey('status')
        ->and($create['model'])->toHaveKey('password');

    // Mode-specific validation rules
    $createRules = $schema->validationRules('create');
    $editRules = $schema->validationRules('edit');

    expect($createRules)->toHaveKeys(['firstName', 'email', 'password'])
        ->and($createRules)->not->toHaveKey('status')
        ->and($editRules)->toHaveKeys(['firstName', 'status'])
        ->and($editRules)->not->toHaveKey('password')
        ->and($editRules)->not->toHaveKey('email');

    // Full schema generators (migrations & fillable) still see all columns
    expect($schema->migrationColumns())->toHaveKeys(['firstName', 'email', 'password', 'status'])
        ->and($schema->fillableProperties())->toHaveKeys(['firstName', 'email', 'password', 'status']);
});

it('supports per-property hideOnEdit, hideOnCreate, readOnlyOnEdit, and readOnlyOnCreate flags and strips them from projected schema', function () {
    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['name', 'secret', 'code', 'audit_note'],
            'properties' => [
                'name' => ['type' => 'string'],
                'secret' => ['type' => 'string', 'hideOnEdit' => true],
                'code' => ['type' => 'string', 'readOnlyOnEdit' => true],
                'audit_note' => ['type' => 'string', 'hideOnCreate' => true],
            ],
        ],
        'model' => [
            'name' => '',
            'secret' => '',
            'code' => '',
            'audit_note' => '',
        ],
    ]);

    expect($schema->hasModeRestrictions())->toBeTrue()
        ->and($schema->excludedFields('edit'))->toBe(['secret'])
        ->and($schema->readonlyFields('edit'))->toBe(['code'])
        ->and($schema->excludedFields('create'))->toBe(['audit_note']);

    $edit = $schema->projectForMode('edit');
    expect($edit['schema']['properties'])->not->toHaveKey('secret')
        ->and($edit['schema']['properties']['code']['readOnly'])->toBeTrue()
        ->and($edit['schema']['properties']['code'])->not->toHaveKey('readOnlyOnEdit')
        ->and($edit['schema']['properties']['audit_note'])->not->toHaveKey('hideOnCreate')
        ->and($edit['schema']['required'])->toBe(['name', 'audit_note'])
        ->and($edit['model'])->not->toHaveKey('secret');

    $create = $schema->projectForMode('create');
    expect($create['schema']['properties'])->not->toHaveKey('audit_note')
        ->and($create['schema']['properties']['secret'])->not->toHaveKey('hideOnEdit')
        ->and($create['schema']['properties']['code'])->not->toHaveKey('readOnly')
        ->and($create['schema']['required'])->toBe(['name', 'secret', 'code']);
});

it('supports nested object and array-item exclusions via dot notation and per-property flags', function () {
    $schema = new SchemaDefinition([
        'operations' => [
            'edit' => [
                'exclude' => ['credentials.secret_key', 'items.cost_price'],
            ],
        ],
        'schema' => [
            'type' => 'object',
            'properties' => [
                'credentials' => [
                    'type' => 'object',
                    'required' => ['api_key', 'secret_key'],
                    'properties' => [
                        'api_key' => ['type' => 'string'],
                        'secret_key' => ['type' => 'string'],
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['name', 'cost_price'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'cost_price' => ['type' => 'number'],
                        ],
                    ],
                ],
            ],
        ],
        'model' => [
            'credentials' => [
                'api_key' => 'pub_123',
                'secret_key' => 'sec_456',
            ],
            'items' => [
                ['name' => 'Filter', 'cost_price' => 10.5],
            ],
        ],
    ]);

    expect($schema->unknownOperationFields())->toBe([]);

    $edit = $schema->projectForMode('edit');

    expect($edit['schema']['properties']['credentials']['properties'])->toHaveKey('api_key')
        ->and($edit['schema']['properties']['credentials']['properties'])->not->toHaveKey('secret_key')
        ->and($edit['schema']['properties']['credentials']['required'])->toBe(['api_key'])
        ->and($edit['model']['credentials'])->toBe(['api_key' => 'pub_123'])
        ->and($edit['schema']['properties']['items']['items']['properties'])->toHaveKey('name')
        ->and($edit['schema']['properties']['items']['items']['properties'])->not->toHaveKey('cost_price')
        ->and($edit['model']['items'])->toBe([['name' => 'Filter']]);

    $editRules = $schema->validationRules('edit');
    expect($editRules)->toHaveKey('credentials.api_key')
        ->and($editRules)->not->toHaveKey('credentials.secret_key')
        ->and($editRules)->toHaveKey('items.*.name')
        ->and($editRules)->not->toHaveKey('items.*.cost_price');
});

it('detects unknown field names and unsupported modes in operations config', function () {
    $schema = new SchemaDefinition([
        'operations' => [
            'edit' => [
                'exclude' => ['passwrd'],
                'readonly' => ['non_existent'],
            ],
            'delete' => [
                'exclude' => ['name'],
            ],
        ],
        'schema' => [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'password' => ['type' => 'password'],
            ],
        ],
        'model' => [
            'name' => '',
            'password' => '',
        ],
    ]);

    expect($schema->unknownOperationFields())->toBe([
        'edit.exclude: passwrd',
        'edit.readonly: non_existent',
        'unsupported operation mode [delete]',
    ]);
});
