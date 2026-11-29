<?php

namespace App\Services\Brief;

/**
 * Ce qu'une source apporte au brief : des lignes par section (HTML Telegram déjà échappé,
 * « • … » pour une puce, sinon un sous-titre) et des avertissements « source indisponible ».
 * Une source n'écrit jamais le texte final : MorningBrief l'assemble.
 */
final class BriefPart
{
    /** @var array<int, list<string>> */
    public array $sections = [];

    /** @var list<string> */
    public array $warnings = [];

    public function add(int $section, string $line): self
    {
        $this->sections[$section][] = $line;

        return $this;
    }

    /** @param  list<string>  $lines */
    public function addMany(int $section, array $lines): self
    {
        foreach ($lines as $line) {
            $this->add($section, $line);
        }

        return $this;
    }

    public function warn(string $line): self
    {
        $this->warnings[] = $line;

        return $this;
    }
}
