<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/** Lit les props JSON d'une vue React du budget (attribut data-props de la page). */
trait ReadsBudgetProps
{
    protected function budgetProps(TestResponse $response, string $view): array
    {
        $response->assertOk()->assertSee('data-budget-app="' . $view . '"', false);
        preg_match('~data-budget-app="' . $view . '" data-props="([^"]*)"~', $response->getContent(), $m);
        $this->assertNotEmpty($m, 'props introuvables');

        return json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
    }
}
