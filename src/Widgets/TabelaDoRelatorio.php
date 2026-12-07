<?php

declare(strict_types=1);

namespace Filament\Reports\Widgets;

use Filament\Reports\Servicos\DesenhadorDeBlocos;
use Filament\Reports\Widgets\Concerns\ConstroiBlocoDesenhavel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A tabela de um bloco. Fica com o TableWidget do Filament e nao com um
 * componente proprio: o Table::records() aceita dados fora do Eloquent em
 * qualquer anfitriao, e o motor devolve uma lista de arrays, nunca um
 * Builder. E o mesmo padrao da pre-visualizacao da troca de dados.
 *
 * Paginada (10, 25 ou 50 linhas por pagina) sobre as linhas que o motor
 * devolve: o tecto vem do limite do BlocoDesenhavel (500 fora do assistente,
 * 50 dentro dele; 2000 numa fonte pronta). Sem paginacao, uma tabela de 500
 * linhas fazia da pagina do relatorio um scroll sem fim. Quando a tabela
 * chega ao tecto, a descricao diz que sao as primeiras linhas e, no
 * relatorio, que a lista completa esta na exportacao em Excel (a mesma frase
 * do PDF).
 */
class TabelaDoRelatorio extends BaseWidget
{
    use ConstroiBlocoDesenhavel;

    protected static bool $isLazy = true;

    protected int|string|array $columnSpan = 'full';

    /** @var array<string, mixed>|null */
    private ?array $desenhado = null;

    public function table(Table $table): Table
    {
        $payload = $this->payload();
        $colunas = $payload['columns'] ?? [];
        $categorias = array_fill_keys((array) ($payload['categorias'] ?? []), true);

        return $table
            ->heading($payload['heading'] ?? null)
            ->description($this->avisoDeCorte($payload))
            // Cada bloco e uma tabela com o seu identificador: a pagina de uma nao muda as outras.
            ->identifier($this->bloco === null ? null : 'bloco'.$this->bloco)
            // Dados fora do Eloquent, como na documentacao do Filament: a pesquisa, a ordem e a
            // pagina chegam a funcao e e ela que as aplica, por esta ordem.
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage) use ($payload, $colunas): LengthAwarePaginator {
                $linhas = collect($payload['rows'] ?? [])
                    ->when(filled($search), fn (Collection $linhas): Collection => $linhas->filter(
                        fn (array $linha): bool => collect(array_keys($colunas))->contains(
                            fn (string $chave): bool => is_scalar($linha[$chave] ?? null)
                                && str_contains(Str::lower((string) $linha[$chave]), Str::lower((string) $search)),
                        ),
                    ))
                    ->when(filled($sortColumn), fn (Collection $linhas): Collection => $linhas->sortBy(
                        $sortColumn,
                        SORT_REGULAR,
                        $sortDirection === 'desc',
                    ));

                // Os mesmos botoes de pagina que o Filament mostra nas tabelas do Eloquent: ele
                // pagina com onEachSide(0), e o Laravel, por omissao, com 3 de cada lado.
                return (new LengthAwarePaginator(
                    items: $linhas->forPage($page, $recordsPerPage),
                    total: $linhas->count(),
                    perPage: $recordsPerPage,
                    currentPage: $page,
                    // Varias tabelas na mesma pagina: o paginador leva o nome de pagina da tabela.
                    options: ['pageName' => $this->getTablePaginationPageName()],
                ))->onEachSide(0);
            })
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            // A pesquisa e o gestor de colunas so no relatorio gravado, nao na pre-visualizacao.
            ->searchable($this->configuracao === null)
            ->columns(collect($colunas)
                ->map(fn (string $rotulo, string $chave): TextColumn => TextColumn::make($chave)
                    ->label($rotulo)
                    // Uma medida sai como qualquer coluna numerica do Filament (o formato da lingua
                    // da aplicacao). Uma categoria (ano, turma, numero de cliente) sai como vem.
                    ->when(
                        $chave !== 'dimensao' && ! isset($categorias[$chave]) && self::colunaNumerica($chave, $payload['rows'] ?? []),
                        fn (TextColumn $coluna): TextColumn => $coluna->numeric(),
                    )
                    ->placeholder('sem dados')
                    ->sortable()
                    ->toggleable($this->configuracao === null))
                ->values()
                ->all())
            ->emptyStateHeading('Sem dados para esta configuração')
            ->emptyStateDescription('Muda o domínio, o agrupamento ou os filtros do bloco.')
            ->emptyStateIcon('heroicon-o-table-cells');
    }

    /**
     * Uma tabela que chegou ao tecto do motor mostra so as primeiras linhas.
     * Fora do assistente (limite de 500) acrescenta onde esta o resto.
     *
     * @param  array<string, mixed>  $payload
     */
    private function avisoDeCorte(array $payload): ?string
    {
        $linhas = count($payload['rows'] ?? []);
        $limite = $this->blocoDesenhavel()?->limite ?? 0;
        $cortada = $payload['truncado'] ?? ($limite > 0 && $linhas >= $limite);

        if (! $cortada || $linhas === 0) {
            return null;
        }

        $aviso = $linhas === 1
            ? 'Primeira linha.'
            : 'Primeiras '.number_format($linhas, 0, ',', ' ').' linhas.';

        return $limite >= 500
            ? $aviso.' A lista completa está na exportação em Excel.'
            : $aviso;
    }

    /**
     * Uma coluna e numerica quando a primeira celula preenchida e um numero.
     *
     * @param  list<array<string, mixed>>  $linhas
     */
    private static function colunaNumerica(string $chave, array $linhas): bool
    {
        foreach ($linhas as $linha) {
            $valor = $linha[$chave] ?? null;

            if ($valor === null || $valor === '') {
                continue;
            }

            return is_numeric($valor);
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        if ($this->desenhado !== null) {
            return $this->desenhado;
        }

        $bloco = $this->blocoDesenhavel();

        if ($bloco === null) {
            return $this->desenhado = ['columns' => [], 'rows' => [], 'heading' => null];
        }

        try {
            return $this->desenhado = app(DesenhadorDeBlocos::class)->tabela($bloco);
        } catch (RuntimeException) {
            return $this->desenhado = ['columns' => [], 'rows' => [], 'heading' => null];
        }
    }
}
