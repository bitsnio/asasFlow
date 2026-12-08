<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Generators\Resource;

use Bitsnio\AsasFlow\Foundation\Contracts\GeneratorInterface;
use Bitsnio\AsasFlow\Foundation\Contracts\SchemaArtifactGeneratorInterface;
use Bitsnio\AsasFlow\Foundation\Support\FileHandler;
use Bitsnio\AsasFlow\Foundation\Support\GeneratedBlock;
use Bitsnio\AsasFlow\Foundation\Support\GeneratorSupport;
use Bitsnio\AsasFlow\Foundation\Support\MenuDefinition;
use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;
use Bitsnio\AsasFlow\Foundation\Support\StubRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ResourceGenerator implements GeneratorInterface, SchemaArtifactGeneratorInterface
{
    protected const EXCLUDED_RESOURCE_FIELDS = [
        'password',
        'remember_token',
    ];

    public function __construct(
        protected FileHandler $files,
        protected GeneratorSupport $support,
        protected StubRenderer $stubs,
    ) {}

    public function key(): string
    {
        return 'resources';
    }

    public function generate(
        $module,
        array $definitions,
        array $options = [],
    ): array {
        $results = [];

        foreach ($definitions as $definition) {
            $this->generateNode(
                $module,
                $definition,
                $options,
                $results,
            );
        }

        return $results;
    }

    public function syncFromSchema(
        $module,
        MenuDefinition $definition,
        SchemaDefinition $schema,
        array $options = [],
    ): array {
        if (!$definition->hasResource()) {
            return ['action' => 'skipped'];
        }

        $path = $this->files->getResourcePath(
            $module,
            $definition->resourceRelativePath(),
        );

        $exists = $this->files->exists($path);
        $force = (bool) ($options['force'] ?? false);

        if (!$exists || $force) {
            $this->files->writeFile(
                $path,
                $this->generatedContent($module, $definition, $schema),
                true,
            );

            return [
                'action' => $exists ? 'regenerated' : 'created',
                'path' => $path,
            ];
        }

        $document = $this->files->read($path);

        if (!GeneratedBlock::has($document, 'generated-fields')) {
            return [
                'action' => 'skipped-no-marker',
                'path' => $path,
            ];
        }

        $fieldsContent = $this->buildFields($schema, $definition);

        if ($this->hasLegacyWrappedReturnBlock($document)) {
            $upgraded = $this->upgradeLegacyReturnBlock($document, $fieldsContent);
            $this->files->writeFile($path, $upgraded, true);

            return [
                'action' => 'updated',
                'path' => $path,
            ];
        }

        $this->files->updateGeneratedBlock(
            $path,
            'generated-fields',
            $fieldsContent,
        );

        return [
            'action' => 'updated',
            'path' => $path,
        ];
    }

    protected function generatedContent(
        $module,
        MenuDefinition $definition,
        SchemaDefinition $schema,
    ): string {
        return GeneratedBlock::replace(
            $this->content($module, $definition),
            'generated-fields',
            $this->buildFields($schema, $definition),
        );
    }

    protected function generateNode(
        $module,
        MenuDefinition $definition,
        array $options,
        array &$results,
    ): void {
        if ($definition->hasResource()) {
            $relative = $definition->resourceRelativePath();
            $path = $this->files->getResourcePath($module, $relative);
            $exists = $this->files->exists($path);
            $force = (bool) ($options['force'] ?? false);

            if (!$exists || $force) {
                $this->files->writeFile(
                    $path,
                    $this->content($module, $definition),
                    true,
                );
            }

            $results[] = [
                'name' => $definition->resourceClass,
                'path' => $relative,
                'full_path' => $path,
                'action' => $exists ? 'skipped' : 'created',
            ];
        }

        foreach ($definition->children as $child) {
            $this->generateNode(
                $module,
                $child,
                $options,
                $results,
            );
        }
    }

    protected function content(
        $module,
        MenuDefinition $definition,
    ): string {
        return $this->stubs->renderFile(
            'resource.stub',
            [
                'NAMESPACE' => $this->support->resourceNamespace($module, $definition),
                'CLASS' => $definition->resourceClass,
                'IMPORTS' => $this->support->generatorImports(
                    'resource',
                    [
                        Request::class,
                        JsonResource::class,
                    ],
                ),
                'TRAIT_IMPORTS' => $this->support->traitImports('resource'),
                'TRAITS' => $this->support->traitUsage('resource'),
            ],
        );
    }

    protected function buildFields(SchemaDefinition $schema, ?MenuDefinition $definition = null): string
    {
        if (!$this->support->featureEnabled('resource', 'schema_fields')) {
            return '';
        }

        $properties = $schema->properties();

        if (!$properties) {
            return '';
        }

        $fields = ['id'];

        foreach ($properties as $field => $property) {
            if ($this->shouldExcludeField((string) $field, is_array($property) ? $property : [])) {
                continue;
            }

            $fields[] = (string) $field;
        }

        if ($definition !== null) {
            $codeRule = app(\Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService::class)
                ->resolveConfiguredRuleForTable($definition->tableName(), $definition->module);

            if ($codeRule !== null && !in_array($codeRule['column'], $fields, true)) {
                $fields[] = $codeRule['column'];
            }
        }

        $fields = array_values(array_unique($fields));

        $lines = [];

        foreach ($fields as $field) {
            $lines[] = '            '
                . var_export($field, true)
                . " => \$this->{$field},";
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Detect legacy resource files where `return [...]` or `return parent::toArray(...)`
     * was wrapped inside the generated-fields markers instead of surrounding them.
     */
    protected function hasLegacyWrappedReturnBlock(string $document): bool
    {
        $pattern = '/\/\/ @asasflow:generated-fields:start(.*?)\/\/ @asasflow:generated-fields:end/s';

        if (preg_match($pattern, $document, $matches) !== 1) {
            return false;
        }

        return preg_match('/\breturn\s*(\[|parent::toArray\b)/', $matches[1]) === 1;
    }

    /**
     * Upgrade a legacy outer-wrapped generated-fields block into the inner-array layout
     * so developers can add custom fields before/after the generated block inside `return [ ... ];`.
     */
    protected function upgradeLegacyReturnBlock(string $document, string $fieldsContent): string
    {
        $pattern = '/^[ \t]*\/\/ @asasflow:generated-fields:start.*?\/\/ @asasflow:generated-fields:end/ms';

        $replacement = "        return [\n"
            . "        // @asasflow:generated-fields:start\n"
            . $fieldsContent . "\n"
            . "        // @asasflow:generated-fields:end\n"
            . "        ];";

        return (string) preg_replace($pattern, $replacement, $document, 1);
    }

    protected function shouldExcludeField(string $field, array $property): bool
    {
        if (in_array($field, self::EXCLUDED_RESOURCE_FIELDS, true)) {
            return true;
        }

        if (($property['writeOnly'] ?? false) === true) {
            return true;
        }

        $inputType = $property['widget']['formlyConfig']['templateOptions']['type']
            ?? $property['widget']['formlyConfig']['props']['type']
            ?? null;

        return $inputType === 'password';
    }
}
