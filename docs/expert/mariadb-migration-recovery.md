# MariaDB 10.6: восстановление миграций Expert

## Причина сбоя

Миграция `2026_11_26_000009_link_questions_to_expert_records` создавала внешний ключ с автоматически сформированным именем `expert_question_research_object_expert_research_object_id_foreign` длиной 65 символов. MariaDB 10.6 ограничивает имя идентификатора 64 символами.

Исправленная `000009` назначает короткие имена новым ключам и умеет завершить создание ожидаемых ключей в уже существующих таблицах связей. Это нужно потому, что DDL MariaDB фиксируется пооперационно: при прежней версии файла первая таблица и первый внешний ключ могли сохраниться, хотя миграция завершилась ошибкой и не попала в таблицу `migrations`.

Миграция продолжает работу только при наличии ожидаемых столбцов. Перед добавлением составного первичного ключа она проверяет `NULL` и дубликаты, а перед добавлением FK — целевую таблицу и сиротские ссылки. При несовместимом состоянии выполнение останавливается с ошибкой; таблицы и строки не удаляются.

## Перед восстановлением production

1. Убедитесь, что исправленный код миграции доставлен на тот же release, откуда будет запускаться Artisan.
2. Сделайте штатную резервную копию БД и зафиксируйте используемую схему/БД. Не запускайте `migrate:fresh` или `migrate:reset`.
3. Все запросы ниже для `information_schema` являются только читающими. Замените `YOUR_DATABASE` на имя фактической production-БД.

```sql
SELECT VERSION() AS mariadb_version, DATABASE() AS current_database;

SELECT migration, batch
FROM migrations
WHERE migration IN (
  '2026_09_12_000000_create_expert_core_tables',
  '2026_11_26_000009_link_questions_to_expert_records',
  '2026_11_26_000010_add_receipt_details_to_expert_project_materials',
  '2026_11_26_000011_create_expert_volumes_table'
)
ORDER BY migration;

SELECT TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'YOUR_DATABASE'
  AND TABLE_NAME IN ('expert_projects', 'expert_question_research_object', 'expert_question_finding', 'expert_project_materials', 'expert_volumes');

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'YOUR_DATABASE'
  AND TABLE_NAME IN ('expert_projects', 'expert_question_research_object', 'expert_question_finding', 'expert_project_materials', 'expert_volumes')
ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_in_index
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = 'YOUR_DATABASE'
  AND TABLE_NAME IN ('expert_projects', 'expert_question_research_object', 'expert_question_finding', 'expert_project_materials', 'expert_volumes')
GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE
ORDER BY TABLE_NAME, INDEX_NAME;

SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME,
       k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
       r.UPDATE_RULE, r.DELETE_RULE
FROM information_schema.KEY_COLUMN_USAGE AS k
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS AS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.TABLE_NAME = k.TABLE_NAME
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
WHERE k.CONSTRAINT_SCHEMA = 'YOUR_DATABASE'
  AND k.TABLE_NAME IN ('expert_projects', 'expert_question_research_object', 'expert_question_finding', 'expert_project_materials', 'expert_volumes')
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;
```

Ожидаемые столбцы:

- `expert_projects`: таблица должна присутствовать после `2026_09_12_000000_create_expert_core_tables`;
- `expert_question_research_object`: `expert_question_id`, `expert_research_object_id`;
- `expert_question_finding`: `expert_question_id`, `expert_finding_id`.

Если ошибка приложения сообщает, что `expert_projects` отсутствует, а `2026_09_12_000000_create_expert_core_tables` имеет статус `Pending`, причина — Expert-схема не применена к выбранной базе. Это происходит раньше `000009`; исправление имени FK само по себе таблицу `expert_projects` не создаёт. Проверьте, что Artisan подключён к нужной БД, затем примените штатные pending-миграции. Не запускайте `000009` отдельно, пока её предыдущие миграции и целевые таблицы не отмечены как выполненные.

В этом репозитории `docker compose up` сам по себе миграции не запускает: контейнерный `entrypoint.sh` подготавливает runtime-пути и запускает PHP-FPM. Скрипт `deploy-app` вызывает миграции, но уже после старта/перезапуска приложения; во время deployment новый код может получить запрос до готовности схемы. При production deployment ограничьте пользовательский трафик до успешного завершения миграций; если миграция завершилась ошибкой, приложение не следует оставлять на несовместимой схеме.

Итоговая схема должна содержать по составному первичному ключу, обратному индексу по второму столбцу и по два FK с `ON DELETE CASCADE` на каждой таблице. Короткие имена вторичных индексов и внешних ключей: `eqro_object_idx`, `eqro_question_fk`, `eqro_object_fk`, `eqf_finding_idx`, `eqf_question_fk`, `eqf_finding_fk`. MariaDB отображает имя первичного ключа как `PRIMARY`, в том числе для составных PK. Старое автоматически сгенерированное имя первого FK допустимо, если его столбец, цель и действие удаления соответствуют указанным выше.

Если любая из миграций `000009`–`000011` уже отмечена в `migrations`, но относящаяся к ней фактическая схема неполная, **не удаляйте строку и не запускайте миграцию повторно вручную**. Остановите deployment и подготовьте отдельную forward-only repair migration после анализа результатов запросов. Если `000009` отмечена и её схема полная, а `000010`/`000011` ещё pending, их можно завершить общей командой `migrate` ниже.

Если таблица содержит неожиданные/недостающие столбцы, другой PK/FK, `NULL`, дубликаты или ссылки на отсутствующие строки, остановите deployment. Сохраните вывод запросов и устраните конкретное расхождение отдельным согласованным исправлением. Не очищайте таблицы ради повторного запуска.

Если одна из pivot-таблиц существует, эти read-only проверки покажут строки, которые помешали бы восстановлению PK/FK. Запускайте проверки только для существующих таблиц:

```sql
SELECT COUNT(*) AS null_key_rows
FROM expert_question_research_object
WHERE expert_question_id IS NULL OR expert_research_object_id IS NULL;

SELECT COUNT(*) AS duplicate_key_groups
FROM (
  SELECT expert_question_id, expert_research_object_id
  FROM expert_question_research_object
  GROUP BY expert_question_id, expert_research_object_id
  HAVING COUNT(*) > 1
) AS duplicates;

SELECT COUNT(*) AS orphan_rows
FROM expert_question_research_object AS link
LEFT JOIN expert_questions AS question ON question.id = link.expert_question_id
LEFT JOIN expert_research_objects AS object ON object.id = link.expert_research_object_id
WHERE question.id IS NULL OR object.id IS NULL;

SELECT COUNT(*) AS null_key_rows
FROM expert_question_finding
WHERE expert_question_id IS NULL OR expert_finding_id IS NULL;

SELECT COUNT(*) AS duplicate_key_groups
FROM (
  SELECT expert_question_id, expert_finding_id
  FROM expert_question_finding
  GROUP BY expert_question_id, expert_finding_id
  HAVING COUNT(*) > 1
) AS duplicates;

SELECT COUNT(*) AS orphan_rows
FROM expert_question_finding AS link
LEFT JOIN expert_questions AS question ON question.id = link.expert_question_id
LEFT JOIN expert_findings AS finding ON finding.id = link.expert_finding_id
WHERE question.id IS NULL OR finding.id IS NULL;
```

## Продолжение прерванного deployment

Если `000009` отсутствует в `migrations`, а pivot-таблицы отсутствуют либо соответствуют частично созданной схеме этой миграции, запустите из каталога Laravel-приложения (в репозитории это `server/`). Та же команда штатно применяет pending `000010`/`000011`, если `000009` уже записана и её схема полная:

```bash
cd /var/www/smeta-expert/server
php artisan migrate:status --env=production
php artisan migrate --env=production --force
```

Путь `/var/www/smeta-expert/server` — пример: используйте реальный путь release на production. Команда `migrate` повторно вызовет исправленную `000009`, достроит отсутствующие индексы/FK, а затем применит оставшиеся `000010` и `000011` в штатном порядке. Laravel сам отметит миграции после успешного выполнения; вручную менять таблицу `migrations` не нужно.

После выполнения повторите запросы к `migrations` и `information_schema` выше. Убедитесь, что `000009`, `000010` и `000011` отмечены, две таблицы связей и ожидаемые ключи существуют, а в `expert_project_materials` присутствуют столбцы `source`, `received_at`, `received_via`, `cover_material_public_id`, `expert_volume_id` и их FK/индекс. Если `migrate` остановилась на проверке несовместимой схемы, не повторяйте команду до выяснения причины.

Не запускайте rollback на production в рамках восстановления: он не нужен для завершения прерванной миграции и может затронуть данные. `down()` миграций 000009–000011 сохраняют защиту от удаления таблиц/столбцов при наличии пользовательских данных; rollback проверяется только на изолированной тестовой БД.

