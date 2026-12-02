# Automatic Code & Document Number Generation

---

- [Overview](#overview)
- [How It Works](#how-it-works)
- [Step-by-Step: Adding an Auto-Generated Code](#step-by-step)
    - [Step 1: Configure the Table Rule in Module Config](#step-1-module-config)
    - [Step 2: Configure the Field in the JSON Schema](#step-2-json-schema)
    - [Step 3: Generate Artifacts from Schema](#step-3-generate)
- [Configuration Options Reference](#configuration-options)
- [Multi-Module Examples](#multi-module-examples)

<a name="overview"></a>
## Overview

Many entry forms require consistent entity codes or transactional document numbers — such as **Site Codes** (`SITE-0001`), **Category Codes** (`CAT-0001`), **Customer Codes** (`CUST-0001`), **Work Order Numbers** (`WO-2026-0001`), or **Invoice Numbers** (`CINV-2026-0001`).

AsasFlow provides a centralized, zero-boilerplate **Code Generator** (`Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService`) that automatically generates and assigns sequential codes when records are created.

---

<a name="how-it-works"></a>
## How It Works

1. **Module-Owned Configuration (`Modules/{Module}/config/config.php`)**:
   Each module defines its own table rules under the `'codes'` key in its `config/config.php` file.
2. **Frontend `localStorage` Schema Compatibility**:
   Because the frontend fetches `GET /schema?link=...` once and caches the schema in `localStorage` until `schema_updated_at` changes, `GET /schema` stays **100% static** (no dynamic sequence number is baked into the cached schema).
3. **Automatic Generation on `POST` (`Model::creating`)**:
   Every generated model uses the `BelongsToTenant` trait. During `Model::creating`, if the configured code column (`code`, `work_order_number`, `invoice_number`, etc.) is empty or omitted, `CodeGeneratorService` atomically generates and assigns the next code before the `INSERT` runs.
4. **Tenant-Isolated & Deletion-Safe Sequences (`asasflow_code_sequences`)**:
   - Counters are tracked per `tenant_id + table:column + period` in `asasflow_code_sequences` using row-level database locks (`SELECT ... FOR UPDATE`).
   - **Tenant #1** and **Tenant #2** each get their own independent sequence starting at `0001`.
   - Deleting a record (e.g. `SITE-0002`) never causes the next record to collide (`SITE-0003` is issued next).
   - If a table already contains seeded records, `CodeGeneratorService` automatically detects the highest existing number and continues from `max + 1`.

---

<a name="step-by-step"></a>
## Step-by-Step: Adding an Auto-Generated Code

Follow these 3 steps whenever you want a resource to have an auto-generated code or document number.

<a name="step-1-module-config"></a>
### Step 1: Configure the Table Rule in Module Config

Open your module's `Modules/{Module}/config/config.php` and add your table name under `'codes'`:

```php
<?php

return [
    'codes' => [
        // Master entity code: SITE-0001, SITE-0002, ...
        'sites' => [
            'column' => 'code',
            'prefix' => 'SITE',
            'padding' => 4,
            'include_year' => false,
        ],

        // Transactional document number with year: WO-2026-0001, WO-2026-0002, ...
        'work_orders' => [
            'column' => 'work_order_number',
            'prefix' => 'WO',
            'padding' => 4,
            'include_year' => true,
        ],
    ],
];
```

> {info} **Generator Safety Net:** Once a table is listed under `'codes'` in `Modules/{Module}/config/config.php`, AsasFlow's `MigrationGenerator`, `ModelGenerator`, `ResourceGenerator`, and `RequestGenerator` automatically know about that column! Even if you completely omit the column from `schema/*.json`, `asasflow:generate-from-schema` will still add it to the database migration, the Model's `$fillable`, and the API `JsonResource` output.

---

<a name="step-2-json-schema"></a>
### Step 2: Configure the Field in the JSON Schema

How you define the code field in `Modules/{Module}/schema/{Resource}.json` depends on how you want the **frontend entry form** to look.

> {warning} **Important:** Never put an auto-generated code column in the schema's `"required": [...]` array (or if you do, `RequestGenerator` will automatically convert its backend validation rule from `'required'` to `'nullable'` so the form can be submitted without typing a code).

Choose one of the **3 patterns** below:

#### Option A: Completely Omitted or Hidden on the Entry Form (Recommended for System Numbers)
Use this when the user should **not** see or touch the code box when creating a record, while table listings and API responses still return `"code": "SITE-0001"`.

- **Either omit `"code"` from `schema/{Resource}.json` completely** (the generators will still add it to the DB migration, Model `$fillable`, and API Resource from your `config/config.php` rule!),
- **Or mark it as a hidden widget** in `schema/{Resource}.json`:

```json
{
    "schema": {
        "title": "Raise Work Order",
        "type": "object",
        "required": ["customer_location_id", "priority"],
        "properties": {
            "work_order_number": {
                "type": ["string", "null"],
                "title": "Work Order Number",
                "maxLength": 100,
                "readOnly": true,
                "description": "Auto-generated on creation (e.g. WO-2026-0001).",
                "widget": {
                    "formlyConfig": {
                        "type": "hidden"
                    }
                }
            }
        }
    },
    "model": {
        "work_order_number": null
    }
}
```

---

#### Option B: Visible Read-Only / Disabled Input on the Form
Use this when you want the user to see a disabled input box with an `"Auto-generated"` placeholder on the **Create** form, and see the assigned code (e.g. `"SITE-0001"`) inside the disabled box on the **Edit** form (`GET /schema?link=core/tenancy/sites&id=1`):

```json
{
    "schema": {
        "title": "Site / Branch",
        "type": "object",
        "required": ["name"],
        "properties": {
            "name": {
                "type": "string",
                "title": "Site / Branch Name"
            },
            "code": {
                "type": ["string", "null"],
                "title": "Site Code",
                "maxLength": 50,
                "readOnly": true,
                "widget": {
                    "formlyConfig": {
                        "type": "input",
                        "props": {
                            "disabled": true,
                            "readonly": true,
                            "placeholder": "Auto-generated (e.g. SITE-0001)"
                        }
                    }
                }
            }
        }
    },
    "model": {
        "name": "",
        "code": null
    }
}
```

---

#### Option C: Editable Input with Automatic Fallback (Optional Manual Override)
Use this for setup/master forms (such as `ServiceCategories`) where an administrator *may* want to type a custom code like `"HVAC"`, or leave it blank to let the backend generate `"CAT-0001"`:

```json
{
    "schema": {
        "title": "Service Category",
        "type": "object",
        "required": ["name"],
        "properties": {
            "name": {
                "type": "string",
                "title": "Category Name"
            },
            "code": {
                "type": ["string", "null"],
                "title": "Category Code",
                "maxLength": 50,
                "widget": {
                    "formlyConfig": {
                        "type": "input",
                        "props": {
                            "placeholder": "Leave blank to auto-generate (e.g. CAT-0001)"
                        }
                    }
                }
            }
        }
    },
    "model": {
        "name": "",
        "code": ""
    }
}
```

- If the user submits `"code": ""` or `"code": null`, the backend generates `"CAT-0001"`.
- If the user submits `"code": "hvac"`, the backend normalizes it to `"HVAC"` and saves it.

---

<a name="step-3-generate"></a>
### Step 3: Generate Artifacts from Schema

Run the schema generator for your module:

```bash
php artisan asasflow:generate-from-schema {Module}
```

This automatically updates:
- **Migration**: Ensures the code column (`string`, `nullable`) exists on the table.
- **Model**: Ensures the code column is in `$fillable` and `BelongsToTenant` is attached.
- **FormRequest**: Marks the code column as `'nullable'` so `POST` requests without a code pass validation.
- **Resource**: Includes `'code' => $this->code` in the API response payload.

---

<a name="configuration-options"></a>
## Configuration Options Reference

Each table entry under `'codes'` in `Modules/{Module}/config/config.php` supports the following options:

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `column` | `string` | `'code'` | The database column to populate (e.g. `'code'`, `'work_order_number'`, `'invoice_number'`). |
| `prefix` | `string` | Auto-derived from table | Short uppercase prefix prepended to the code (e.g. `'SITE'`, `'CAT'`, `'WO'`). |
| `padding` | `int` | `4` | Zero-padding length for the numeric counter (`4` produces `0001`). |
| `include_year` | `bool` | `false` | When `true`, inserts the 4-digit year between prefix and counter (`WO-2026-0001`) and resets sequences per year. |
| `separator` | `string` | `'-'` | Character joining prefix, optional year, and padded number. |
| `uppercase` | `bool` | `true` | Automatically converts generated or manual codes to uppercase. |
| `allow_manual_override` | `bool` | `true` | When `true`, preserves a non-empty user-supplied code instead of overwriting it. Set to `false` to strictly enforce system-generated codes even if the request payload sends a value. |
| `enabled` | `bool` | `true` | Set to `false` to disable automatic code generation for a specific table. |

Global defaults can be customized in `config/asasflow/codes.php`.

---

<a name="multi-module-examples"></a>
## Multi-Module Examples

| Module | Config File | Table | Column | Prefix | `include_year` | Generated Output |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Core** | `Modules/Core/config/config.php` | `sites` | `code` | `SITE` | `false` | `SITE-0001` |
| **VMS** | `Modules/Vms/config/config.php` | `service_categories` | `code` | `CAT` | `false` | `CAT-0001` |
| **VMS** | `Modules/Vms/config/config.php` | `services` | `code` | `SRV` | `false` | `SRV-0001` |
| **VMS** | `Modules/Vms/config/config.php` | `vendors` | `code` | `VND` | `false` | `VND-0001` |
| **VMS** | `Modules/Vms/config/config.php` | `vendor_contracts` | `contract_number` | `VCON` | `true` | `VCON-2026-0001` |
| **CRM** | `Modules/Crm/config/config.php` | `customers` | `code` | `CUST` | `false` | `CUST-0001` |
| **CRM** | `Modules/Crm/config/config.php` | `customer_locations` | `code` | `LOC` | `false` | `LOC-0001` |
| **CRM** | `Modules/Crm/config/config.php` | `customer_contracts` | `contract_number` | `CCON` | `true` | `CCON-2026-0001` |
| **CRM** | `Modules/Crm/config/config.php` | `work_orders` | `work_order_number` | `WO` | `true` | `WO-2026-0001` |
| **FieldOps** | `Modules/FieldOps/config/config.php` | `service_visits` | `visit_number` | `VST` | `true` | `VST-2026-0001` |
| **FieldOps** | `Modules/FieldOps/config/config.php` | `job_completions` | `completion_number` | `CMP` | `true` | `CMP-2026-0001` |
| **Receivables** | `Modules/Receivables/config/config.php` | `customer_invoices` | `invoice_number` | `CINV` | `true` | `CINV-2026-0001` |
| **Receivables** | `Modules/Receivables/config/config.php` | `customer_payments` | `receipt_number` | `RCPT` | `true` | `RCPT-2026-0001` |
| **Payables** | `Modules/Payables/config/config.php` | `vendor_invoices` | `invoice_number` | `VINV` | `true` | `VINV-2026-0001` |
| **Payables** | `Modules/Payables/config/config.php` | `vendor_payments` | `payment_number` | `VPAY` | `true` | `VPAY-2026-0001` |
