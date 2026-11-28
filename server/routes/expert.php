<?php

use App\Http\Controllers\Api\Expert\ConversationContextController;
use App\Http\Controllers\Api\Expert\ConversationController;
use App\Http\Controllers\Api\Expert\DeadlineExtensionController;
use App\Http\Controllers\Api\Expert\FindingController;
use App\Http\Controllers\Api\Expert\MaterialController;
use App\Http\Controllers\Api\Expert\MaterialPageReviewController;
use App\Http\Controllers\Api\Expert\MaterialSheetController;
use App\Http\Controllers\Api\Expert\MessageController;
use App\Http\Controllers\Api\Expert\MessageFeedbackController;
use App\Http\Controllers\Api\Expert\MessageStreamController;
use App\Http\Controllers\Api\Expert\ProjectController;
use App\Http\Controllers\Api\Expert\PartyController;
use App\Http\Controllers\Api\Expert\QuestionController;
use App\Http\Controllers\Api\Expert\ResearchObjectController;
use App\Http\Controllers\Api\Expert\SheetReferenceController;
use App\Http\Controllers\Api\Expert\StorageController;
use App\Http\Controllers\Api\Expert\VolumeController;
use App\Http\Controllers\Api\Expert\VolumeInventoryController;
use Illuminate\Support\Facades\Route;

Route::prefix('expert')->middleware('auth:sanctum')->group(function () {
    Route::get('storage', StorageController::class);
    Route::apiResource('projects', ProjectController::class)->names([
        'index' => 'expert.projects.index',
        'store' => 'expert.projects.store',
        'show' => 'expert.projects.show',
        'update' => 'expert.projects.update',
        'destroy' => 'expert.projects.destroy',
    ]);
    Route::get('projects/{project}/research-objects', [ResearchObjectController::class, 'index']);
    Route::post('projects/{project}/research-objects', [ResearchObjectController::class, 'store']);
    Route::patch('research-objects/{researchObject}', [ResearchObjectController::class, 'update']);
    Route::delete('research-objects/{researchObject}', [ResearchObjectController::class, 'destroy']);
    Route::get('projects/{project}/parties', [PartyController::class, 'index']);
    Route::post('projects/{project}/parties', [PartyController::class, 'store']);
    Route::patch('parties/{party}', [PartyController::class, 'update']);
    Route::delete('parties/{party}', [PartyController::class, 'destroy']);
    Route::get('projects/{project}/questions', [QuestionController::class, 'index']);
    Route::post('projects/{project}/questions', [QuestionController::class, 'store']);
    Route::patch('projects/{project}/questions/{question}', [QuestionController::class, 'update']);
    Route::delete('projects/{project}/questions/{question}', [QuestionController::class, 'destroy']);
    Route::get('projects/{project}/deadline-history', [DeadlineExtensionController::class, 'index']);
    Route::post('projects/{project}/deadline-extensions', [DeadlineExtensionController::class, 'store']);
    Route::get('projects/{project}/conversations', [ConversationController::class, 'index']);
    Route::post('projects/{project}/conversations', [ConversationController::class, 'store']);
    Route::get('projects/{project}/conversations/{conversation}/context', [ConversationContextController::class, 'show']);
    Route::put('projects/{project}/conversations/{conversation}/context', [ConversationContextController::class, 'update']);
    Route::patch('conversations/{conversation}', [ConversationController::class, 'update']);
    Route::delete('conversations/{conversation}', [ConversationController::class, 'destroy']);
    Route::get('conversations/{conversation}/messages', [MessageController::class, 'index']);
    Route::post('conversations/{conversation}/messages', [MessageController::class, 'store']);
    Route::post('conversations/{conversation}/messages/stream', [MessageStreamController::class, 'store']);
    Route::post('conversations/{conversation}/messages/{assistant}/continue/stream', [MessageStreamController::class, 'continue']);
    Route::put('messages/{message}/feedback', [MessageFeedbackController::class, 'upsert']);
    Route::delete('messages/{message}/feedback', [MessageFeedbackController::class, 'destroy']);
    Route::post('conversations/{conversation}/runs/{runId}/cancel', [MessageStreamController::class, 'cancel'])->whereUuid('runId');
    Route::get('projects/{project}/materials', [MaterialController::class, 'index']);
    Route::get('projects/{project}/sheet-reference', SheetReferenceController::class);
    Route::get('projects/{project}/volumes', [VolumeController::class, 'index']);
    Route::post('projects/{project}/volumes', [VolumeController::class, 'store']);
    Route::patch('projects/{project}/volumes/{volume}', [VolumeController::class, 'update']);
    Route::delete('projects/{project}/volumes/{volume}', [VolumeController::class, 'destroy']);
    Route::get('projects/{project}/volumes/{volume}/inventory', [VolumeInventoryController::class, 'index']);
    Route::post('projects/{project}/volumes/{volume}/inventory', [VolumeInventoryController::class, 'store']);
    Route::put('projects/{project}/volumes/{volume}/inventory/{entry}', [VolumeInventoryController::class, 'update'])->whereUuid('entry');
    Route::delete('projects/{project}/volumes/{volume}/inventory/{entry}', [VolumeInventoryController::class, 'destroy'])->whereUuid('entry');
    Route::get('projects/{project}/material-selection-limits', [MaterialController::class, 'selectionLimits']);
    Route::post('projects/{project}/materials', [MaterialController::class, 'store']);
    Route::get('materials/{material}', [MaterialController::class, 'show']);
    Route::get('materials/{material}/pages', [MaterialController::class, 'pages']);
    Route::get('materials/{material}/sheets', [MaterialSheetController::class, 'show']);
    Route::patch('materials/{material}/sheets', [MaterialSheetController::class, 'update']);
    Route::get('materials/{material}/sheets/recognition', [MaterialSheetController::class, 'recognitionStatus']);
    Route::post('materials/{material}/sheets/recognition', [MaterialSheetController::class, 'startRecognition']);
    Route::get('materials/{material}/pages/{pageNumber}/image', [MaterialController::class, 'pageImage'])->whereNumber('pageNumber');
    Route::get('materials/{material}/pages/{pageNumber}/thumbnail', [MaterialController::class, 'pageThumbnail'])->whereNumber('pageNumber');
    Route::get('materials/{material}/pages/{pageNumber}/review', [MaterialPageReviewController::class, 'show'])->where('pageNumber', '[1-9][0-9]{0,8}');
    Route::patch('materials/{material}/pages/{pageNumber}/review', [MaterialPageReviewController::class, 'update'])->where('pageNumber', '[1-9][0-9]{0,8}');
    Route::get('materials/{material}/pages/{pageNumber}/review/ocr', [MaterialPageReviewController::class, 'alternativeOcr'])->where('pageNumber', '[1-9][0-9]{0,8}');
    Route::post('materials/{material}/pages/{pageNumber}/review/ocr', [MaterialPageReviewController::class, 'startAlternativeOcr'])->where('pageNumber', '[1-9][0-9]{0,8}');
    Route::patch('materials/{material}/receipt', [MaterialController::class, 'updateReceipt']);
    Route::patch('materials/{material}/volume', [MaterialController::class, 'updateVolume']);
    Route::get('materials/{material}/content', [MaterialController::class, 'content']);
    Route::get('materials/{material}/thumbnail', [MaterialController::class, 'thumbnail']);
    Route::get('materials/{material}/download', [MaterialController::class, 'download']);
    Route::delete('materials/{material}', [MaterialController::class, 'destroy']);
    Route::get('projects/{project}/findings', [FindingController::class, 'index']);
    Route::post('projects/{project}/findings', [FindingController::class, 'store']);
    Route::patch('findings/{finding}', [FindingController::class, 'update']);
    Route::delete('findings/{finding}', [FindingController::class, 'destroy']);
});
