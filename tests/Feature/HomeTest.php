<?php

use Inertia\Testing\AssertableInertia as Assert;

/**
 * The landing route, which is the reviewer's handbook rather than a splash screen.
 *
 * Two things are pinned here. The first is that the page answers with facts read out of this
 * installation's own configuration, because a handbook that quotes a webhook endpoint somebody has to
 * type by hand is a handbook that will be wrong on the deployed box. The second is the one this page
 * could genuinely get wrong: it is public and unauthenticated, so it must describe the provider
 * connection without ever carrying the credential that describes it.
 *
 * The absence of a credit balance for a guest is deliberately not repeated here - it is asserted on the
 * same route at tests/Feature/Credits/CreditTest.php:185, which is where the shared prop lives.
 */
beforeEach(function () {
    // These tests read props, never markup, and no Vite manifest is built for the test run - so the
    // asset resolution the blade root does is stubbed rather than waited for.
    $this->withoutVite();
});

it('answers a guest at the landing route with the reviewer handbook', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            ->has('facts')
            ->where('facts.baseUrl', 'https://pixelforge.promptedit.dev/v1')
            ->where('facts.model', 'pixelforge-image-1')
            ->where('facts.markupPercent', 25)
            ->where('facts.chargeRounding', 'ceil'),
        );
});

it('prints the webhook endpoint a reviewer has to paste into Pixelforge', function () {
    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('facts.webhookUrl', route('webhooks.pixelforge')),
        );
});

it('says whether the provider is reachable without carrying the credential that makes it so', function () {
    config([
        'ai.providers.pixelforge.key' => 'pf-key-never-rendered-000000',
        'ai.providers.pixelforge.webhook_secret' => 'whsec_never_rendered_000000',
    ]);

    $response = $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('facts.apiKeyConfigured', true)
            ->where('facts.webhookSecretConfigured', true),
        );

    // The props are embedded in the page's JSON, so the rendered document is the whole leak surface.
    $this->assertStringNotContainsString('pf-key-never-rendered-000000', $response->getContent());
    $this->assertStringNotContainsString('whsec_never_rendered_000000', $response->getContent());
});
