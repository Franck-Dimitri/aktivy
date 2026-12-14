<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuse les liens et adresses web dans un texte libre (nom, nom d'entreprise).
 *
 * Des robots s'inscrivent avec une publicité ou une arnaque à la place du nom de l'entreprise,
 * et l'adresse e-mail d'une victime : l'e-mail de confirmation, envoyé par Motriks, leur sert alors
 * à diffuser leur lien. Sans lien, l'inscription ne leur sert plus à rien.
 */
class NoLinks implements ValidationRule
{
    private const PATTERN = '~(https?:|ftp:|://|www\.|\bt\.me/|[a-z0-9-]+\.(?:[a-z]{2,24})/|\b[a-z0-9-]{2,}\.(?:ru|su|cc|xyz|top|click|link|online|site|shop|bet|casino)\b|@)~iu';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match(self::PATTERN, $value)) {
            $fail('Ce champ ne peut pas contenir de lien ni d’adresse web.');
        }
    }
}
