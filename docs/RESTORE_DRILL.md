# Шаблон отчёта о restore drill (TEST-02)

Документ заполняется по результатам реального восстановления на отдельном хосте.
До заполнения факт drill считается **НЕ выполненным**.

| Поле | Значение |
|---|---|
| Дата и время начала/окончания | — |
| Ответственный | — |
| Источник backup (идентификатор/BACKUP_PATH) | — |
| SHA-256 архива БД | — |
| SHA-256 архива вложений | — |
| Целевой хост (отличный от исходного) | — |
| Версия приложения и APP_KEY (ссылка на защищённое хранилище) | — |
| Команды импорта БД | — |
| Команды восстановления вложений | — |
| Контрольные количества (`tools/verify-backup.php`) | — |
| Файлов: количество / байты / SHA-256 (`files:verify`) | — |
| Расшифровка тестового секрета с отдельным APP_KEY | — |
| RTO (фактическое время до готовности) | — |
| RPO (возраст последней восстановленной транзакции) | — |
| Расхождения и инциденты | — |
| Подпись ответственного | — |

## P2-4: контроль архива аудита (restore drill)

Команды механизма архива (выполняются на исходном хосте; это проверка целостности,
а не восстановление на другом хосте):

```bash
php artisan audit:archive
php artisan audit:archive:verify --company=<company_id> --json
php artisan audit:archive:prune --dry-run
php artisan audit:restore-drill --company=<company_id> --limit=10 --json
```

`audit:archive` печатает `entries`, `batches`, `cutoff`; `audit:archive:prune`
печатает `dry_run`, `batches`, `entries`, `cutoff`.

Поля вывода `audit:archive:verify --json`: `ok`, `checked_at`, `company_id`,
`batches`, `entries`, `mismatches` (причина расхождения: `payload_hash_mismatch`,
`entry_hash_mismatch`, `chain_break`, `batch_chain_break`, `manifest_hash_mismatch`,
`entry_count_mismatch`). Выходной код `1` при любом расхождении; каждое расхождение
пишет `audit.archive.tampered` с `company_id`, `batch_key`, `audit_log_id`, `reason`.

Поля вывода `audit:restore-drill --json`: `ok`, `company_id`, `batches`, `entries`,
`preview_count`, `head_entry_hash`, `tail_entry_hash`, `latest_manifest_hash`,
`verified`, `mismatches`, `preview` (только метаданные: `audit_log_id`, `batch_key`,
`action`, `source_created_at`, `payload_hash`, `prev_hash`, `entry_hash`; сырые
значения журнала не выводятся). Выходной код `1`, если хэши расходятся или архив
компании пуст. При указании `--company` проверка и дрилл ограничены этой компанией;
записи с NULL company не попадают в архив и не показываются.

Заполнить по факту реального прогона (пока — не заполнено):

| Поле | Значение |
|---|---|
| Дата прогона | — |
| company_id | — |
| Команда и полный вывод `audit:archive:verify --json` | — |
| Батчей / записей в архиве | — |
| `head_entry_hash` / `tail_entry_hash` | — |
| `latest_manifest_hash` | — |
| Команда и полный вывод `audit:restore-drill --json` | — |
| Exit code verify / drill | — |

Ограничение: после `audit:archive:prune` удалённые батчи уже не проверяются;
верификация начинает цепочку с первого уцелевшего хэша компании (manifest
уцелевших батчей продолжает проверяться). Перенос на отдельный хост и сверка
с backup в этом разделе не выполнялись.

## Локально НЕ проверено

- Восстановление на другом хосте, отличном от источника backup.
- Доставка копий во внешнее хранилище и проверка их изолированности.
- RTO/RPO под рабочей нагрузкой.
- Перезапуск scheduler/worker/Reverb и срабатывание алертов на целевой инфраструктуре.

После реального drill заменить этот раздел на факт/метрики и приложить вывод команд.
