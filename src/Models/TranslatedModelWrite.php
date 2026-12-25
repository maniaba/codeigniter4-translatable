<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use Closure;
use CodeIgniter\Model;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Locale\Locales;

/**
 * A one-use source write with translations supplied by the application.
 */
final class TranslatedModelWrite
{
    /**
     * @var array<string, array{values: array<string, string>, hashes: array<string, string>}>
     */
    private array $translations = [];

    /**
     * @internal Use the model's withTranslations() method.
     *
     * @param Closure(array<string, array{values: array<string, string>, hashes: array<string, string>}>, Closure(): (bool|int|string)): (bool|int|string) $write
     */
    public function __construct(private readonly Model $model, private readonly Closure $write)
    {
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $expectedSourceHashes
     */
    public function withTranslations(string $locale, array $values, array $expectedSourceHashes = []): self
    {
        $locale         = Locales::canonical($locale);
        $previous       = $this->translations[$locale]['values'] ?? [];
        $previousHashes = $this->translations[$locale]['hashes'] ?? [];

        $this->translations[$locale] = [
            'values' => array_replace($previous, $values),
            'hashes' => array_replace(array_diff_key($previousHashes, $values), $expectedSourceHashes),
        ];

        return $this;
    }

    /**
     * @param array<string, mixed>|object|null $row
     */
    public function insert(array|object|null $row = null, bool $returnID = true): bool|int|string
    {
        return $this->run(fn (): bool|int|string => $this->model->insert($row, $returnID));
    }

    /**
     * @param array<string, mixed>|object|null $row
     */
    public function update(int|string $id, array|object|null $row = null): bool
    {
        return $this->run(fn (): bool => $this->model->update($id, $row)) === true;
    }

    /**
     * @param array<string, mixed>|object $row
     */
    public function save(array|object $row): bool
    {
        return $this->run(fn (): bool => $this->model->save($row)) === true;
    }

    /**
     * @param Closure(): (bool|int|string) $operation
     */
    private function run(Closure $operation): bool|int|string
    {
        $translations       = $this->translations;
        $this->translations = [];
        if ($translations === []) {
            throw InvalidTranslation::because('noPendingTranslations');
        }

        return ($this->write)($translations, $operation);
    }
}
