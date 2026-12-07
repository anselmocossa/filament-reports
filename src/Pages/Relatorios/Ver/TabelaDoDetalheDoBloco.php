<?php

declare(strict_types=1);

namespace Filament\Reports\Pages\Relatorios\Ver;

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Reports\Ligadores\Empresa;
use Filament\Reports\Models\BlocoDeRelatorio;
use Filament\Reports\Pages\Relatorios\VerRelatorio;
use Filament\Reports\Servicos\DesenhadorDeBlocos;
use Filament\Reports\Servicos\DTO\BlocoDesenhavel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Component;
use RuntimeException;

/**
 * O detalhe por LINK, companheiro da tabela de um bloco agregado: nunca
 * substitui o widget da tabela, que continua embutido tal e qual, so
 * acrescenta a accao "Ver detalhe" por linha, que ele proprio nao tem.
 *
 * Usa o MESMO calculo do desenhador que o widget usa, e junta um link para a
 * pagina do relatorio com ?bloco={id}&categoria={valor}, por querystring,
 * nunca por estado partilhado.
 *
 * So e embutido quando o bloco tem dimensao E colunas de detalhe: sem uma das
 * duas nao ha nada para mostrar.
 */
class TabelaDoDetalheDoBloco extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public ?string $bloco = null;

    public ?string $relatorio = null;

    /**
     * As datas desta visita, quando o relatorio pergunta o periodo ao
     * executar: sem elas este companheiro ficava sempre vazio, porque o bloco
     * gravado nunca tem o de e o ate.
     */
    public ?string $de = null;

    public ?string $ate = null;

    /** @var view-string */
    protected string $view = 'filament-panels::resources.relation-manager';

    public function render(): View
    {
        return view($this->view);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function linha(): ?BlocoDeRelatorio
    {
        if ($this->bloco === null) {
            return null;
        }

        $escola = app(Empresa::class)->actual();

        if ($escola === null) {
            return null;
        }

        return BlocoDeRelatorio::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $escola)
            ->find($this->bloco);
    }

    /** @return array{columns: array<string, string>, rows: list<array<string, mixed>>, heading: ?string} */
    protected function payload(): array
    {
        $bloco = $this->linha();

        if ($bloco === null) {
            return ['columns' => [], 'rows' => [], 'heading' => null];
        }

        try {
            return app(DesenhadorDeBlocos::class)->tabela($this->desenhavel($bloco));
        } catch (RuntimeException) {
            return ['columns' => [], 'rows' => [], 'heading' => null];
        }
    }

    /**
     * O bloco gravado tal e qual quando nao ha datas desta visita; quando ha,
     * monta-se o mesmo objecto a mao, so com o de e o ate trocados.
     */
    private function desenhavel(BlocoDeRelatorio $bloco): BlocoDesenhavel
    {
        if ($this->de === null && $this->ate === null) {
            return BlocoDesenhavel::doModelo($bloco);
        }

        $bloco->loadMissing('relatorio');

        $datas = (array) ($bloco->relatorio?->datas ?? []);
        $datas['de'] = $this->de;
        $datas['ate'] = $this->ate;

        return new BlocoDesenhavel(
            tenantId: $bloco->tenant_id,
            dominio: $bloco->dominio,
            tipo: $bloco->tipo->value,
            titulo: $bloco->titulo,
            config: $bloco->config ?? [],
            filtrosDoBloco: $bloco->filtros ?? [],
            filtrosDoRelatorio: $bloco->relatorio?->filtros ?? [],
            datas: $datas,
            limite: 500,
        );
    }

    public function table(Table $table): Table
    {
        $payload = $this->payload();
        $colunas = $payload['columns'] ?? [];
        $temDimensao = array_key_exists('dimensao', $colunas);

        return $table
            ->identifier('detalheDoBloco')
            // Dados fora do Eloquent, como na documentacao do Filament: a ordem e a pagina
            // chegam a funcao e e ela que as aplica.
            ->records(function (?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage) use ($payload): LengthAwarePaginator {
                $linhas = collect($payload['rows'] ?? [])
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
            ->columns(collect($colunas)
                ->map(fn (string $rotulo, string $chave): TextColumn => TextColumn::make($chave)
                    ->label($rotulo)
                    // Os valores saem como numa coluna numerica do Filament; a categoria como vem.
                    ->when($chave !== 'dimensao', fn (TextColumn $coluna): TextColumn => $coluna->numeric())
                    ->placeholder('sem dados')
                    ->sortable())
                ->values()
                ->all())
            ->recordActions([
                Action::make('ver_detalhe')
                    ->label('Ver detalhe')
                    ->color('gray')
                    ->icon('heroicon-o-magnifying-glass-plus')
                    ->visible(fn (): bool => $temDimensao)
                    ->url(function (array $record) use ($temDimensao): ?string {
                        if (! $temDimensao || $this->relatorio === null || $this->bloco === null) {
                            return null;
                        }

                        // Os parametros a mais vao como querystring. O
                        // `dimensao_id` e a chave CRUA que o motor devolve ao
                        // lado do rotulo nas dimensoes de relacao: o detalhe
                        // filtra pela chave, nunca pelo texto apresentado.
                        return VerRelatorio::getUrl([
                            'relatorio' => $this->relatorio,
                            'bloco' => $this->bloco,
                            'categoria' => (string) ($record['dimensao_id'] ?? $record['dimensao'] ?? ''),
                        ]);
                    }),
            ])
            ->emptyStateHeading('Sem categorias para detalhar')
            ->emptyStateIcon('heroicon-o-magnifying-glass-plus');
    }
}
