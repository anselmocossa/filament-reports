<?php

declare(strict_types=1);

use Filament\Reports\Enums\TipoBlocoRelatorio;
use Filament\Reports\Models\BlocoDeRelatorio;
use Filament\Reports\Tests\Support\Cenario;
use Filament\Reports\Widgets\TabelaDoRelatorio;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Livewire;

/*
| O gestor de colunas do Filament, montado dentro do assistente (tabela de
| pre-visualizacao embutida num passo do wizard), enchia o console com
| «column is not defined». Na pre-visualizacao as colunas escolhem-se no
| formulario: a tabela sai sem gestor. No relatorio gravado o gestor fica.
*/

it('a tabela da pre-visualizacao nao tem gestor de colunas', function (): void {
    $this->actingAs(Cenario::conta());
    Cenario::vendas();

    $tabela = Livewire::test(TabelaDoRelatorio::class, ['configuracao' => [
        'dominio' => 'vendas',
        'tipo' => TipoBlocoRelatorio::Tabela->value,
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]])->instance()->getTable();

    expect($tabela->getColumns())->not->toBeEmpty()
        ->and($tabela->hasToggleableColumns())->toBeFalse();
});

it('a tabela do relatorio gravado mantem o gestor de colunas', function (): void {
    $quem = Cenario::conta();
    Cenario::vendas();
    $relatorio = Cenario::relatorio($quem);
    $this->actingAs($quem);

    $bloco = BlocoDeRelatorio::query()->create([
        'relatorio_id' => $relatorio->getKey(),
        'ordem' => 1,
        'tipo' => TipoBlocoRelatorio::Tabela,
        'dominio' => 'vendas',
        'titulo' => 'Valor por loja',
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]);

    $widget = Livewire::test(TabelaDoRelatorio::class, ['bloco' => $bloco->getKey()])->instance();
    $tabela = $widget->getTable();

    expect($tabela->getColumns())->not->toBeEmpty()
        ->and($tabela->hasToggleableColumns())->toBeTrue()
        // Cada bloco com o seu identifier: varias tabelas na pagina nao partilham o ?page=.
        ->and($tabela->getIdentifier())->toBe('bloco'.$bloco->getKey())
        ->and($widget->getTableRecords()->getPageName())->toBe($widget->getTablePaginationPageName())
        ->and($widget->getTablePaginationPageName())->not->toBe('page');
});

/*
| A tabela de um bloco pagina (10, 25 ou 50 linhas): sem paginacao, uma tabela
| de 500 linhas fazia da pagina do relatorio um scroll sem fim. Quando chega
| ao tecto do motor, a descricao diz que sao as primeiras linhas.
*/

it('a tabela do bloco pagina de 10 em 10', function (): void {
    $this->actingAs(Cenario::conta());
    Cenario::vendas();

    $widget = Livewire::test(TabelaDoRelatorio::class, ['configuracao' => [
        'dominio' => 'vendas',
        'tipo' => TipoBlocoRelatorio::Tabela->value,
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]])->instance();
    $tabela = $widget->getTable();
    $registos = $widget->getTableRecords();

    // Com uma lista simples o Filament mostrava as linhas todas: tem de vir um paginador.
    expect($tabela->isPaginated())->toBeTrue()
        ->and($tabela->getPaginationPageOptions())->toBe([10, 25, 50])
        ->and($tabela->getDefaultPaginationPageOption())->toBe(10)
        ->and($registos)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($registos->total())->toBe(2)
        ->and($registos->perPage())->toBe(10)
        // Os botoes de pagina usam o nome do paginador: tem de ser o que a tabela le.
        ->and($registos->getPageName())->toBe($widget->getTablePaginationPageName())
        // Os botoes de pagina do Filament: 1 2 3 4 ... 49 50, nao 1 a 10 ... 49 50.
        ->and($registos->onEachSide)->toBe(0);
});

it('a tabela avisa quando chega ao tecto do motor', function (): void {
    $this->actingAs(Cenario::conta());
    Cenario::vendas();

    $configuracao = fn (int $limite): array => [
        'dominio' => 'vendas',
        'tipo' => TipoBlocoRelatorio::Tabela->value,
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
        'limite' => $limite,
    ];

    $cortada = Livewire::test(TabelaDoRelatorio::class, ['configuracao' => $configuracao(1)])->instance()->getTable();
    $inteira = Livewire::test(TabelaDoRelatorio::class, ['configuracao' => $configuracao(500)])->instance()->getTable();

    expect($cortada->getDescription())->toBe('Primeira linha.')
        ->and($inteira->getDescription())->toBeNull();
});

/*
| As tabelas dos blocos usam a formatacao do Filament: uma medida e uma coluna
| numeric() (o formato da lingua da aplicacao), uma categoria sai como vem, uma
| celula vazia mostra o placeholder, e todas as colunas se ordenam. No
| relatorio gravado ha ainda a caixa de pesquisa, como numa tabela do painel.
*/

it('as colunas da tabela formatam como as do Filament', function (): void {
    $this->actingAs(Cenario::conta());
    Cenario::vendas();

    $tabela = Livewire::test(TabelaDoRelatorio::class, ['configuracao' => [
        'dominio' => 'vendas',
        'tipo' => TipoBlocoRelatorio::Tabela->value,
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]])->instance()->getTable();

    expect($tabela->getColumn('valor')->isNumeric())->toBeTrue()
        // A categoria nunca leva o formato de numero: um ano 2026 nao vira 2 026.
        ->and($tabela->getColumn('dimensao')->isNumeric())->toBeFalse()
        ->and($tabela->getColumn('valor')->isSortable())->toBeTrue()
        ->and($tabela->getColumn('dimensao')->isSortable())->toBeTrue()
        ->and($tabela->getColumn('valor')->getPlaceholder())->toBe('sem dados')
        // Na pre-visualizacao do assistente nao ha caixa de pesquisa.
        ->and($tabela->isSearchable())->toBeFalse();
});

it('a tabela do relatorio gravado pesquisa e ordena como no Filament', function (): void {
    $quem = Cenario::conta();
    Cenario::vendas();
    $relatorio = Cenario::relatorio($quem);
    $this->actingAs($quem);

    $bloco = BlocoDeRelatorio::query()->create([
        'relatorio_id' => $relatorio->getKey(),
        'ordem' => 1,
        'tipo' => TipoBlocoRelatorio::Tabela,
        'dominio' => 'vendas',
        'titulo' => 'Valor por loja',
        'config' => ['dimensao' => 'loja', 'colunas' => ['valor']],
    ]);

    $lojas = fn ($teste): array => collect($teste->instance()->getTableRecords()->items())->pluck('dimensao')->values()->all();
    $teste = Livewire::test(TabelaDoRelatorio::class, ['bloco' => $bloco->getKey()]);

    expect($teste->instance()->getTable()->isSearchable())->toBeTrue()
        ->and($lojas($teste->sortTable('valor')))->toBe(['Matola', 'Baixa'])
        ->and($lojas($teste->sortTable('valor', 'desc')))->toBe(['Baixa', 'Matola'])
        ->and($lojas($teste->searchTable('matola')))->toBe(['Matola']);
});
