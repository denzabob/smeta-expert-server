<?php

namespace App\Providers;

use App\Domain\PriceIndices\Application\Contracts\ClassifierHttpTransport;
use App\Domain\PriceIndices\Infrastructure\Http\LaravelClassifierHttpTransport;
use App\Domain\PriceIndices\Infrastructure\Parsing\ClassifierArchiveCommandRunner;
use App\Domain\PriceIndices\Infrastructure\Parsing\ProcessClassifierArchiveCommandRunner;
use App\Models\Chat\ChatConversation;
use App\Models\Expert\ExpertProject;
use App\Models\Idea;
use App\Models\Material;
use App\Models\MaterialDimensionParseFailure;
use App\Models\MaterialDimensionRule;
use App\Models\MaterialTypePattern;
use App\Models\ProjectLaborWork;
use App\Models\ProjectLaborWorkStep;
use App\Observers\ProjectLaborWorkObserver;
use App\Observers\ProjectLaborWorkStepObserver;
use App\Policies\ChatConversationPolicy;
use App\Policies\ExpertProjectPolicy;
use App\Policies\IdeaPolicy;
use App\Policies\MaterialDimensionParseFailurePolicy;
use App\Policies\MaterialDimensionRulePolicy;
use App\Policies\MaterialPolicy;
use App\Policies\MaterialTypePatternPolicy;
use App\Services\Expert\ExpertMaterialTextExtractor;
use App\Services\Expert\ExpertMaterialTextExtractorInterface;
use App\Services\Expert\ExpertSemanticTaskClassifier;
use App\Services\Expert\ExpertSemanticContextResolver;
use App\Services\Expert\ExpertRouterSemanticContextResolver;
use App\Services\Expert\NullExpertSemanticTaskClassifier;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ClassifierHttpTransport::class, LaravelClassifierHttpTransport::class);
        $this->app->bind(ClassifierArchiveCommandRunner::class, ProcessClassifierArchiveCommandRunner::class);
        $this->app->bind(ExpertMaterialTextExtractorInterface::class, ExpertMaterialTextExtractor::class);
        $this->app->singleton(ExpertSemanticTaskClassifier::class, NullExpertSemanticTaskClassifier::class);
        $this->app->bind(ExpertSemanticContextResolver::class, ExpertRouterSemanticContextResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (array_keys(\App\Services\Storage\StorageFileReferences::SOURCES) as $model) {
            $model::observe(\App\Observers\StorageFileReferenceObserver::class);
        }
        foreach ([\App\Models\Project::class, \App\Models\Supplier::class, \App\Models\PriceList::class,
            \App\Models\EvidenceRecord::class, \App\Models\FinishedProductPriceSource::class,
            \App\Models\FinishedProductSpecification::class, \App\Models\RevisionRun::class,
            \App\Models\Material::class, \App\Models\RevisionRunItem::class, \App\Models\PriceExtraction::class] as $model) {
            $model::observe(\App\Observers\StorageCascadeReferenceObserver::class);
        }
        Relation::morphMap([
            'material' => \App\Models\Material::class,
            'project_position' => \App\Models\ProjectPosition::class,
            'project_fitting' => \App\Models\ProjectFitting::class,
            'operation' => \App\Models\Operation::class,
            'labor' => \App\Models\ProjectProfileRate::class,
            'product' => \App\Models\Material::class,
            'project_labor_work' => \App\Models\ProjectLaborWork::class,
            'expense' => \App\Models\Expense::class,
            'evidence_record' => \App\Models\EvidenceRecord::class,
            'material_price_history' => \App\Models\MaterialPriceHistory::class,
            'operation_price' => \App\Models\OperationPrice::class,
            'price_list_version' => \App\Models\PriceListVersion::class,
        ]);

        Gate::policy(Material::class, MaterialPolicy::class);
        Gate::policy(MaterialDimensionRule::class, MaterialDimensionRulePolicy::class);
        Gate::policy(MaterialDimensionParseFailure::class, MaterialDimensionParseFailurePolicy::class);
        Gate::policy(MaterialTypePattern::class, MaterialTypePatternPolicy::class);
        Gate::policy(Idea::class, IdeaPolicy::class);
        Gate::policy(ChatConversation::class, ChatConversationPolicy::class);
        Gate::policy(ExpertProject::class, ExpertProjectPolicy::class);

        \App\Models\ProjectPosition::observe(\App\Observers\ProjectPositionMaterialPriceObserver::class);
        ProjectLaborWork::observe(ProjectLaborWorkObserver::class);
        ProjectLaborWorkStep::observe(ProjectLaborWorkStepObserver::class);
    }
}
