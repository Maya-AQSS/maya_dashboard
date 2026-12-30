<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tablas y campos de maya_dms que puede mirar una regla de condiciones, y columnas con la persona a la
 * que avisar. Solo estados, fechas, números e identificadores: quien escribe la regla no tiene por qué
 * poder abrir los documentos que cuenta.
 *
 * Quien protege los datos es maya_dms, con esta misma lista (App\Notifications\Rules\ConditionCatalog);
 * aquí se rechaza al guardar lo que allí no se va a ejecutar. El formulario ofrece estos campos en
 * `conditionFieldCatalog.ts`.
 */
final class NotificationConditionCatalog
{
    /** @var array<string, array{fields: list<string>, recipients: list<string>}> */
    public const TABLES = [
        'entity_versions' => [
            'fields' => ['versionable_type', 'status', 'version_number', 'created_by', 'published_by', 'published_at', 'created_at', 'updated_at'],
            'recipients' => ['created_by', 'published_by'],
        ],
        'document_reviews' => [
            'fields' => ['status', 'stage', 'reviewer_id', 'reviewed_at', 'created_at'],
            'recipients' => ['reviewer_id'],
        ],
        'documents' => [
            'fields' => ['process_id', 'template_id', 'created_at', 'updated_at', 'deleted_at'],
            'recipients' => [],
        ],
        'document_blocks' => [
            'fields' => ['is_filled', 'locked_by', 'locked_at', 'last_edited_by', 'updated_at'],
            'recipients' => ['locked_by', 'last_edited_by'],
        ],
        'template_reviewers' => [
            'fields' => ['status', 'stage', 'user_id', 'created_at'],
            'recipients' => ['user_id'],
        ],
        'document_shares' => [
            'fields' => ['permission', 'user_id', 'granted_by', 'created_at'],
            'recipients' => ['user_id', 'granted_by'],
        ],
        'themes' => [
            'fields' => ['status', 'is_system', 'created_by', 'created_at', 'deleted_at'],
            'recipients' => ['created_by'],
        ],
        'comments' => [
            'fields' => ['commentable_type', 'author_id', 'created_at', 'deleted_at'],
            'recipients' => ['author_id'],
        ],
        'anchored_comments' => [
            'fields' => ['anchor_is_valid', 'anchor_last_synced_at', 'created_at'],
            'recipients' => [],
        ],
    ];

    /** Filas que puede contar una regla (`params.max_rows`), también en maya_dms. */
    public const MAX_ROWS = 1000;

    private function __construct() {}
}
