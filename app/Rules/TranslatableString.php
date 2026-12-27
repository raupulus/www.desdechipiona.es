<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Regla de validación que acepta tanto una cadena simple (para el idioma activo `locale`)
 * como un objeto asociativo de traducciones (`{"es": "...", "en": "..."}`) restringido
 * a los idiomas configurados en `content_ingestion.available_locales`.
 */
class TranslatableString implements ValidationRule
{
    /**
     * @param  int|null  $maxLength  Longitud máxima permitida por cada idioma (null sin límite)
     * @param  bool  $requireNonEmpty  Si debe contener al menos un texto no vacío
     */
    public function __construct(
        private readonly ?int $maxLength = null,
        private readonly bool $requireNonEmpty = false,
    ) {}

    /**
     * Valida que el valor sea una cadena o un mapa válido de traducciones.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($this->requireNonEmpty && $trimmed === '') {
                $fail("El campo {$attribute} no puede estar vacío.");

                return;
            }
            if ($this->maxLength !== null && mb_strlen($value) > $this->maxLength) {
                $fail("El campo {$attribute} no puede superar los {$this->maxLength} caracteres.");
            }

            return;
        }

        if (! is_array($value) || $value === []) {
            $fail("El campo {$attribute} debe ser un texto o un objeto de traducciones por idioma (es/en).");

            return;
        }

        $allowedLocales = (array) config('content_ingestion.available_locales', ['es', 'en']);
        $hasNonEmpty = false;

        foreach ($value as $locale => $text) {
            if (! is_string($locale) || ! in_array($locale, $allowedLocales, true)) {
                $fail("El campo {$attribute} contiene un idioma no soportado (permitidos: ".implode(', ', $allowedLocales).').');

                return;
            }

            if ($text === null) {
                continue;
            }

            if (! is_string($text)) {
                $fail("Cada traducción de {$attribute} debe ser una cadena de texto.");

                return;
            }

            if (trim($text) !== '') {
                $hasNonEmpty = true;
            }

            if ($this->maxLength !== null && mb_strlen($text) > $this->maxLength) {
                $fail("La traducción «{$locale}» de {$attribute} no puede superar los {$this->maxLength} caracteres.");

                return;
            }
        }

        if ($this->requireNonEmpty && ! $hasNonEmpty) {
            $fail("El campo {$attribute} debe incluir al menos una traducción no vacía.");
        }
    }
}
