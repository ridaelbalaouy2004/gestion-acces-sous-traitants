<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NavigationContextTest extends TestCase
{
    public function test_same_page_redirect_preserves_query_context_from_same_origin_referer(): void
    {
        $path = '/__test/navigation-context';

        Route::middleware('web')->post($path, fn () => redirect($path.'?search=current&notice=success'));

        $response = $this
            ->withHeader('Referer', url($path).'?search=old&page=4&status=pending')
            ->post($path);

        $response->assertRedirect(url($path).'?search=current&page=4&status=pending&notice=success');
    }

    public function test_redirect_to_another_path_does_not_inherit_source_query_parameters(): void
    {
        Route::middleware('web')->post(
            '/__test/navigation-context/action',
            fn () => redirect('/__test/navigation-context/resource?created=1'),
        );

        $response = $this
            ->withHeader(
                'Referer',
                url('/__test/navigation-context/list').'?search=teams&page=3',
            )
            ->post('/__test/navigation-context/action');

        $response->assertRedirect(url('/__test/navigation-context/resource?created=1'));
    }

    public function test_external_referer_query_parameters_are_not_preserved(): void
    {
        $path = '/__test/navigation-context/external-referer';

        Route::middleware('web')->post($path, fn () => redirect($path.'?notice=success'));

        $response = $this
            ->withHeader('Referer', 'https://external.example'.$path.'?search=private')
            ->post($path);

        $response->assertRedirect(url($path).'?notice=success');
    }
}
