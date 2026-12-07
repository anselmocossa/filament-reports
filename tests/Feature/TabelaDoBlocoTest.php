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
        ->and($registos->getPageName())->toBe($widget->getTablePaginationPageName());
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
