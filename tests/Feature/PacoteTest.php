<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\Reports\Enums\TipoBlocoRelatorio;
use Filament\Reports\Models\BlocoDeRelatorio;
use Filament\Reports\Pages\CentroDeRelatorios;
use Filament\Reports\Pages\DefinicoesDosRelatorios;
use Filament\Reports\Pages\Relatorios\AssistenteDeRelatorio;
use Filament\Reports\Pages\Relatorios\VerRelatorio;
use Filament\Reports\ReportsPlugin;
use Filament\Reports\Resources\RelatorioResource;
use Filament\Reports\Tests\Support\Cenario;
use Filament\Reports\Widgets\GraficoDoRelatorio;
use Filament\Reports\Widgets\IndicadorDoRelatorio;
use Filament\Reports\Widgets\TabelaDoRelatorio;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

it('arranca o provider e junta a configuracao reports.*', function (): void {
    expect(config('reports.permissoes.ver_centro'))->toBe('View:CentroDeRelatorios')
        ->and(config('reports.permissoes.gerir'))->toBe('Gerir:Relatorio')
        ->and(config('reports.dominios'))->toBe([]);
});

it('o plugin tem o id reports e regista os ecras no painel', function (): void {
    $painel = Filament::getPanel('teste');

    expect(ReportsPlugin::make()->getId())->toBe('reports')
        ->and($painel->getPages())->toContain(CentroDeRelatorios::class, AssistenteDeRelatorio::class, VerRelatorio::class)
        ->and($painel->getResources())->toContain(RelatorioResource::class);
});

/*
| Os widgets dos blocos so vivem dentro das paginas do relatorio, que os embutem
| por Livewire. Registados como widgets do painel, o Dashboard por omissao do
| Filament (que lista todos) mostrava-os como tres caixas vazias no fim.
*/

it('os widgets dos blocos nao entram no Dashboard por omissao', function (): void {
    $painel = Filament::getPanel('teste');
    Filament::setCurrentPanel($painel);

    expect($painel->getWidgets())->not->toContain(GraficoDoRelatorio::class)
        ->and($painel->getWidgets())->not->toContain(IndicadorDoRelatorio::class)
        ->and($painel->getWidgets())->not->toContain(TabelaDoRelatorio::class)
        ->and((new Dashboard)->getWidgets())->toBe($painel->getWidgets());
});

it('os widgets dos blocos continuam a desenhar-se dentro do relatorio', function (): void {
    $quem = Cenario::conta();
    Cenario::vendas();
    $relatorio = Cenario::relatorio($quem);
    $this->actingAs($quem);

    $bloco = BlocoDeRelatorio::query()->create([
        'relatorio_id' => $relatorio->getKey(),
        'ordem' => 9,
        'tipo' => TipoBlocoRelatorio::Tabela,
        'dominio' => 'vendas',
        'titulo' => 'Tabela por loja',
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]);

    Livewire::test(TabelaDoRelatorio::class, ['bloco' => $bloco->getKey()])
        ->assertSee('Matola');
});

it('aceita trocar o ecra do centro por uma subclasse do projecto, sem duplicar', function (): void {
    $subclasse = get_class(new class extends CentroDeRelatorios {});

    $painel = Panel::make()->id('outro')->path('outro')
        ->pages([$subclasse])
        ->plugin(ReportsPlugin::make()->centro($subclasse));

    expect(array_count_values($painel->getPages())[$subclasse])->toBe(1)
        ->and($painel->getPages())->not->toContain(CentroDeRelatorios::class);
});

it('as migracoes do plugin criam as cinco tabelas', function (): void {
    foreach (['relatorios', 'blocos_relatorio', 'corridas_relatorio', 'agendamentos_relatorio', 'medidas_de_relatorio'] as $tabela) {
        expect(Schema::hasTable($tabela))->toBeTrue($tabela);
    }

    expect(Schema::hasColumn('blocos_relatorio', 'colunas_do_detalhe'))->toBeTrue();
});

it('o rollback das migracoes do plugin limpa as tabelas', function (): void {
    $migracao = require __DIR__.'/../../database/migrations/2026_10_28_210000_criar_tabelas_dos_relatorios.php';
    $migracao->down();

    expect(Schema::hasTable('relatorios'))->toBeFalse()
        ->and(Schema::hasTable('medidas_de_relatorio'))->toBeFalse();

    $migracao->up();
    expect(Schema::hasTable('relatorios'))->toBeTrue();
});

it('os nomes publicos sao em ingles: rotas, comandos e etiquetas de publicacao', function (): void {
    $this->actingAs(Cenario::conta(['View:CentroDeRelatorios', 'View:DefinicoesDosRelatorios']));

    expect(parse_url(CentroDeRelatorios::getUrl(), PHP_URL_PATH))->toEndWith('/reports')
        ->and(parse_url(AssistenteDeRelatorio::getUrl(), PHP_URL_PATH))->toEndWith('/reports/wizard')
        ->and(parse_url(DefinicoesDosRelatorios::getUrl(), PHP_URL_PATH))->toEndWith('/reports/settings')
        ->and(array_keys(Artisan::all()))->toContain('reports:run-schedules', 'reports:prune-runs')
        ->and(ServiceProvider::publishableGroups())->toContain('reports-config', 'reports-migrations');
});
