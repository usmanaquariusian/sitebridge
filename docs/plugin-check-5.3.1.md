# Plugin Check 2.2.0 results for 5.3.1

See [the engineering review](testing-5.3.1.md) for triage and the reason for the single atomic replacement annotation. The runs overlap.

## Packaged directory category

### Errors (0)

### Warnings (57)

| Code | Count | Locations |
|---|---:|---|
| Squiz.PHP.DiscouragedFunctions.Discouraged | 2 | copy.php#332, copy.php#356 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#95, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#93 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#95 |
| WordPress.Security.NonceVerification.Recommended | 18 | guide.php#52, manager.php#401, manager.php#402, manager.php#403, manager.php#651, manager.php#652, manager.php#1513, manager.php#1514, manager.php#1515, manager.php#1564, manager.php#1565, manager.php#1596, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 3 | copy.php#385, copy.php#433, manager.php#25 |

## Control without the annotation

### Errors (1)

| Code | Count | Locations |
|---|---:|---|
| WordPress.WP.AlternativeFunctions.rename_rename | 1 | replace.php#160 |

### Warnings (57)

| Code | Count | Locations |
|---|---:|---|
| Squiz.PHP.DiscouragedFunctions.Discouraged | 2 | copy.php#332, copy.php#356 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#95, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#93 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#95 |
| WordPress.Security.NonceVerification.Recommended | 18 | guide.php#52, manager.php#401, manager.php#402, manager.php#403, manager.php#651, manager.php#652, manager.php#1513, manager.php#1514, manager.php#1515, manager.php#1564, manager.php#1565, manager.php#1596, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 3 | copy.php#385, copy.php#433, manager.php#25 |

## Packaged standard categories and runtime

### Errors (0)

### Warnings (58)

| Code | Count | Locations |
|---|---:|---|
| PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall | 1 | manager.php#95 |
| Squiz.PHP.DiscouragedFunctions.Discouraged | 2 | copy.php#332, copy.php#356 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | manager.php#107, manager.php#109, manager.php#149, manager.php#1057, manager.php#1236, copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#95, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#93 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#95 |
| WordPress.Security.NonceVerification.Recommended | 18 | manager.php#401, manager.php#402, manager.php#403, manager.php#651, manager.php#652, manager.php#1513, manager.php#1514, manager.php#1515, manager.php#1564, manager.php#1565, manager.php#1596, guide.php#52, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 3 | manager.php#25, copy.php#385, copy.php#433 |
