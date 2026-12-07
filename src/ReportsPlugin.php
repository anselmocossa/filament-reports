<?php

declare(strict_types=1);

namespace Filament\Reports;

use BackedEnum;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Reports\Ligadores\CabecalhoDosDocumentos;
use Filament\Reports\Ligadores\Empresa;
use Filament\Reports\Ligadores\Ficheiros;
use Filament\Reports\Ligadores\Modulos;
use Filament\Reports\Ligadores\Periodos;
use Filament\Reports\Ligadores\RegraDeAprovacao;
use Filament\Reports\Pages\CentroDeRelatorios;
use Filament\Reports\Pages\DefinicoesDosRelatorios;
use Filament\Reports\Pages\Relatorios\AssistenteDeRelatorio;
use Filament\Reports\Pages\Relatorios\Centro\TabelaDoCentro;
use Filament\Reports\Pages\Relatorios\Ver\TabelaDeAgendamentos;
use Filament\Reports\Pages\Relatorios\Ver\TabelaDeCorridas;
use Filament\Reports\Pages\Relatorios\Ver\TabelaDoDetalhe;
use Filament\Reports\Pages\Relatorios\Ver\TabelaDoDetalheDoBloco;
use Filament\Reports\Pages\Relatorios\VerRelatorio;
use Filament\Reports\Resources\RelatorioResource;
use Filament\Reports\Widgets\GraficoDoRelatorio;
use Filament\Reports\Widgets\IndicadorDoRelatorio;
use Filament\Reports\Widgets\TabelaDoRelatorio;
use InvalidArgumentException;
use UnitEnum;

/**
 * O centro de relatorios num painel.
 *
 * Cada opcao posta por um metodo sobrepoe-se a config('reports.*') quando o
 * painel se regista, como no plugin Changelog: quem le a configuracao
 * (servicos, comandos agendados, trabalhos na fila) nao precisa de conhecer o
 * plugin. O Filament monta os paineis no arranque de cada pedido, comando e
 * trabalho, por isso a sobreposicao vale em todos. Sem metodos, a configuracao
 * fica como esta.
 *
 * O menu e por painel: le-se do plugin do painel actual.
 *
 * Cada ecra pode ser trocado por uma subclasse do projecto (migalhas, rotulos,
 * chaves de permissao proprias): a rota e a permissao do Shield vem do slug e
 * do nome curto da classe, que a subclasse mantem.
 */
class ReportsPlugin implements Plugin
{
    /** Metodo do plugin => chave em config('reports.ligadores') e o contrato. */
    protected const LIGADORES = [
        'tenant' => ['Empresa', Empresa::class],
        'modules' => ['Modulos', Modulos::class],
        'files' => ['Ficheiros', Ficheiros::class],
        'documentHeader' => ['CabecalhoDosDocumentos', CabecalhoDosDocumentos::class],
        'periods' => ['Periodos', Periodos::class],
        'approvalRule' => ['RegraDeAprovacao', RegraDeAprovacao::class],
    ];

    protected bool $enabled = true;

    /** @var class-string<CentroDeRelatorios> */
    protected string $centro = CentroDeRelatorios::class;

    /** @var class-string<AssistenteDeRelatorio> */
    protected string $assistente = AssistenteDeRelatorio::class;

    /** @var class-string<VerRelatorio> */
    protected string $ver = VerRelatorio::class;

    /** @var class-string<RelatorioResource> */
    protected string $recurso = RelatorioResource::class;

    /** @var class-string<DefinicoesDosRelatorios> */
    protected string $definicoes = DefinicoesDosRelatorios::class;

    protected bool|Closure $shouldRegisterNavigation = false;

    protected string|Closure|null $navigationLabel = null;

    protected string|BackedEnum|Closure|null $navigationIcon = null;

    protected string|BackedEnum|Closure|null $activeNavigationIcon = null;

    protected string|UnitEnum|Closure|null $navigationGroup = null;

    protected int|Closure|null $navigationSort = null;

    /** @var array<string, mixed> chave de config('reports.*') => valor */
    protected array $configuracao = [];

    /** @var array<string, list<string>> '*' ou a classe do modelo => colunas */
    protected array $colunasEscondidas = [];

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    /** O plugin do painel actual, ou null quando o painel nao o tem. */
    public static function current(): ?static
    {
        $painel = Filament::getCurrentOrDefaultPanel();
        $id = app(static::class)->getId();

        if ($painel === null || ! $painel->hasPlugin($id)) {
            return null;
        }

        $plugin = $painel->getPlugin($id);

        return $plugin instanceof static ? $plugin : null;
    }

    public function getId(): string
    {
        return 'reports';
    }

    public function enabled(bool $condition = true): static
    {
        $this->enabled = $condition;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    // Ecras

    /** @param  class-string<CentroDeRelatorios>  $class */
    public function centerPage(string $class): static
    {
        $this->centro = $class;

        return $this;
    }

    /** @param  class-string<AssistenteDeRelatorio>  $class */
    public function wizardPage(string $class): static
    {
        $this->assistente = $class;

        return $this;
    }

    /** @param  class-string<VerRelatorio>  $class */
    public function reportPage(string $class): static
    {
        $this->ver = $class;

        return $this;
    }

    /** @param  class-string<DefinicoesDosRelatorios>  $class */
    public function settingsPage(string $class): static
    {
        $this->definicoes = $class;

        return $this;
    }

    /** @param  class-string<RelatorioResource>  $class */
    public function resource(string $class): static
    {
        $this->recurso = $class;

        return $this;
    }

    /**
     * @deprecated 1.1.0 Use centerPage(); removed in 2.0.
     *
     * @param  class-string<CentroDeRelatorios>  $classe
     */
    public function centro(string $classe): static
    {
        return $this->centerPage($classe);
    }

    /**
     * @deprecated 1.1.0 Use wizardPage(); removed in 2.0.
     *
     * @param  class-string<AssistenteDeRelatorio>  $classe
     */
    public function assistente(string $classe): static
    {
        return $this->wizardPage($classe);
    }

    /**
     * @deprecated 1.1.0 Use reportPage(); removed in 2.0.
     *
     * @param  class-string<VerRelatorio>  $classe
     */
    public function ver(string $classe): static
    {
        return $this->reportPage($classe);
    }

    /**
     * @deprecated 1.1.0 Use settingsPage(); removed in 2.0.
     *
     * @param  class-string<DefinicoesDosRelatorios>  $classe
     */
    public function definicoes(string $classe): static
    {
        return $this->settingsPage($classe);
    }

    /**
     * @deprecated 1.1.0 Use resource(); removed in 2.0.
     *
     * @param  class-string<RelatorioResource>  $classe
     */
    public function recurso(string $classe): static
    {
        return $this->resource($classe);
    }

    // Menu (por painel)

    public function registerNavigation(bool|Closure $condition = true): static
    {
        $this->shouldRegisterNavigation = $condition;

        return $this;
    }

    public function navigationLabel(string|Closure|null $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function navigationIcon(string|BackedEnum|Closure|null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function activeNavigationIcon(string|BackedEnum|Closure|null $icon): static
    {
        $this->activeNavigationIcon = $icon;

        return $this;
    }

    public function navigationGroup(string|UnitEnum|Closure|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function navigationSort(int|Closure|null $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function shouldRegisterNavigation(): bool
    {
        return (bool) value($this->shouldRegisterNavigation);
    }

    public function getNavigationLabel(): ?string
    {
        return value($this->navigationLabel);
    }

    public function getNavigationIcon(): string|BackedEnum|null
    {
        return value($this->navigationIcon);
    }

    public function getActiveNavigationIcon(): string|BackedEnum|null
    {
        return value($this->activeNavigationIcon);
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        return value($this->navigationGroup);
    }

    public function getNavigationSort(): ?int
    {
        return value($this->navigationSort);
    }

    // Fontes de dados

    /** @param  list<class-string>  $sources  classes que implementam Motor\DefinicaoDeDominio */
    public function sources(array $sources): static
    {
        return $this->definir('dominios', array_values($sources));
    }

    public function autoSources(bool $condition = true): static
    {
        return $this->definir('fonte_automatica.ligada', $condition);
    }

    /** @param  list<string>  $models  modelos ou recursos; vazio e todos os do projecto */
    public function includeModels(array $models): static
    {
        return $this->definir('fonte_automatica.modelos.incluir', array_values($models));
    }

    /** @param  list<string>  $models  modelos ou recursos que nunca sao fonte */
    public function excludeModels(array $models): static
    {
        return $this->definir('fonte_automatica.modelos.excluir', array_values($models));
    }

    /**
     * Colunas que nunca saem num relatorio. Somam-se as da configuracao, nunca
     * as substituem (o password e os segredos da omissao ficam sempre).
     *
     * @param  list<string>  $columns
     * @param  class-string|null  $model  null vale para todos os modelos
     */
    public function hiddenColumns(array $columns, ?string $model = null): static
    {
        $chave = $model ?? '*';
        $this->colunasEscondidas[$chave] = array_values(array_unique([...($this->colunasEscondidas[$chave] ?? []), ...$columns]));

        return $this;
    }

    // Ligadores

    /** @param  class-string<Empresa>  $class */
    public function tenant(string $class): static
    {
        return $this->ligar('tenant', $class);
    }

    /** @param  class-string<Modulos>  $class */
    public function modules(string $class): static
    {
        return $this->ligar('modules', $class);
    }

    /** @param  class-string<Ficheiros>  $class */
    public function files(string $class): static
    {
        return $this->ligar('files', $class);
    }

    /** @param  class-string<CabecalhoDosDocumentos>  $class */
    public function documentHeader(string $class): static
    {
        return $this->ligar('documentHeader', $class);
    }

    /** @param  class-string<Periodos>  $class */
    public function periods(string $class): static
    {
        return $this->ligar('periods', $class);
    }

    /** @param  class-string<RegraDeAprovacao>  $class */
    public function approvalRule(string $class): static
    {
        return $this->ligar('approvalRule', $class);
    }

    // Permissoes

    /** O papel que ve e gere tudo. */
    public function superAdminRole(string $role): static
    {
        return $this->definir('permissoes.pode_tudo', $role);
    }

    /** As chaves de permissao do centro; so muda as que se passam. */
    public function permissions(?string $viewCenter = null, ?string $manage = null, ?string $settings = null): static
    {
        foreach (['ver_centro' => $viewCenter, 'gerir' => $manage, 'definicoes' => $settings] as $chave => $valor) {
            if ($valor !== null) {
                $this->definir('permissoes.'.$chave, $valor);
            }
        }

        return $this;
    }

    // Exportacoes

    public function exportsDisk(string $disk): static
    {
        return $this->definir('disco', $disk);
    }

    public function exportsFolder(string $folder): static
    {
        return $this->definir('pasta', $folder);
    }

    /** Quantas corridas se guardam por relatorio; as mais antigas sao podadas. */
    public function keepRuns(int $runs): static
    {
        return $this->definir('corridas_guardadas', $runs);
    }

    /** Tecto de linhas que um bloco de tabela mostra de uma vez. */
    public function rowsPerBlock(int $rows): static
    {
        return $this->definir('linhas_por_bloco', $rows);
    }

    /** Tecto de linhas de cada tabela no PDF; o Excel leva todas. */
    public function pdfRows(int $rows): static
    {
        return $this->definir('linhas_no_pdf', $rows);
    }

    /** Ficheiro TTF da letra dos graficos do PDF. */
    public function chartFont(string $path): static
    {
        return $this->definir('letra_dos_graficos', $path);
    }

    // Outros

    public function timezone(string $timezone): static
    {
        return $this->definir('fuso', $timezone);
    }

    /** @param  class-string  $model  o modelo dos autores e destinatarios */
    public function userModel(string $model): static
    {
        return $this->definir('utilizador', $model);
    }

    /** O id da empresa quando o projecto so tem uma. */
    public function singleTenantId(string $id): static
    {
        return $this->definir('empresa_unica', $id);
    }

    /** A palavra que o centro usa para a empresa (ex.: «escola»). */
    public function tenantLabel(string $label): static
    {
        return $this->definir('textos.empresa', $label);
    }

    /** O nome no cabecalho do PDF e do Excel, quando a empresa nao grava outro. */
    public function companyName(?string $name): static
    {
        return $this->definir('cabecalho.nome', $name);
    }

    /**
     * O subtitulo do cabecalho (endereco, NUIT, contacto): texto com uma linha
     * por quebra, ou HTML com <b>, <i> e <u>. Ate 3 linhas.
     */
    public function companySubtitle(?string $subtitle): static
    {
        return $this->definir('cabecalho.subtitulo', $subtitle);
    }

    /**
     * O logotipo «do sistema»: endereco ou caminho de uma imagem da pasta
     * public. null usa o do painel (brandLogo); false tira o logotipo.
     */
    public function companyLogo(string|false|null $logo): static
    {
        return $this->definir('cabecalho.logotipo', $logo);
    }

    /** Mostra ou esconde a seccao «Cabeçalho dos documentos» do ecra Definicoes. */
    public function headerSettings(bool $condition = true): static
    {
        return $this->definir('cabecalho.no_ecra', $condition);
    }

    public function register(Panel $panel): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->aplicarConfiguracao();

        // Uma subclasse que o painel ja descobriu na pasta do projecto nao se
        // regista duas vezes (daria duas rotas com o mesmo nome).
        $panel->pages(array_values(array_diff([$this->centro, $this->assistente, $this->ver, $this->definicoes], $panel->getPages())));
        $panel->resources(array_values(array_diff([$this->recurso], $panel->getResources())));
        // Os widgets dos blocos so existem dentro das paginas do relatorio, que os
        // embutem por Livewire: registam-se como componentes e nao como widgets do
        // painel. Como widgets, o Dashboard por omissao do Filament mostrava-os,
        // vazios, no fim da pagina inicial de cada aplicacao.
        $panel->livewireComponents([
            GraficoDoRelatorio::class,
            IndicadorDoRelatorio::class,
            TabelaDoRelatorio::class,
            TabelaDoCentro::class,
            TabelaDeAgendamentos::class,
            TabelaDeCorridas::class,
            TabelaDoDetalhe::class,
            TabelaDoDetalheDoBloco::class,
        ]);
    }

    public function boot(Panel $panel): void {}

    protected function definir(string $chave, mixed $valor): static
    {
        $this->configuracao['reports.'.$chave] = $valor;

        return $this;
    }

    protected function ligar(string $metodo, string $classe): static
    {
        [$chave, $contrato] = static::LIGADORES[$metodo];

        if (! is_a($classe, $contrato, true)) {
            throw new InvalidArgumentException(sprintf('ReportsPlugin::%s() expects a class that implements %s, %s given.', $metodo, $contrato, $classe));
        }

        return $this->definir('ligadores.'.$chave, $classe);
    }

    protected function aplicarConfiguracao(): void
    {
        $configuracao = $this->configuracao;

        if ($this->colunasEscondidas !== []) {
            $escondidas = (array) config('reports.fonte_automatica.colunas_escondidas', []);

            foreach ($this->colunasEscondidas as $chave => $colunas) {
                $escondidas[$chave] = array_values(array_unique([...(array) ($escondidas[$chave] ?? []), ...$colunas]));
            }

            $configuracao['reports.fonte_automatica.colunas_escondidas'] = $escondidas;
        }

        if ($configuracao === []) {
            return;
        }

        config($configuracao);

        // Um ligador ja resolvido guardava a classe antiga.
        foreach (static::LIGADORES as [$chave, $contrato]) {
            if (array_key_exists('reports.ligadores.'.$chave, $configuracao)) {
                app()->forgetInstance($contrato);
            }
        }
    }
}
