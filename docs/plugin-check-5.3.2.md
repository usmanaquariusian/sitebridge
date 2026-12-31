# Plugin Check 2.2.0 results for 5.3.2

See [the engineering review](testing-5.3.2.md) for triage and the reason for the single atomic replacement annotation. The runs overlap.

## Packaged directory category

### Errors (0)

### Warnings (57)

| Code | Count | Locations |
|---|---:|---|
| Squiz.PHP.DiscouragedFunctions.Discouraged | 2 | copy.php#332, copy.php#356 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#109, manager.php#111, manager.php#151, manager.php#1059, manager.php#1238, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, manager.php#109, manager.php#111, manager.php#151, manager.php#1059, manager.php#1238, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#95, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#95 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#97 |
| WordPress.Security.NonceVerification.Recommended | 18 | guide.php#52, manager.php#403, manager.php#404, manager.php#405, manager.php#653, manager.php#654, manager.php#1515, manager.php#1516, manager.php#1517, manager.php#1566, manager.php#1567, manager.php#1598, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 3 | copy.php#385, copy.php#433, manager.php#25 |

## Packaged standard categories and runtime

### Errors (0)

### Warnings (58)

| Code | Count | Locations |
|---|---:|---|
| PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall | 1 | manager.php#97 |
| Squiz.PHP.DiscouragedFunctions.Discouraged | 2 | copy.php#332, copy.php#356 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | manager.php#109, manager.php#111, manager.php#151, manager.php#1059, manager.php#1238, copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | manager.php#109, manager.php#111, manager.php#151, manager.php#1059, manager.php#1238, copy.php#65, copy.php#91, copy.php#95, copy.php#152, copy.php#157, copy.php#250, copy.php#270, copy.php#292, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#95, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#95 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#97 |
| WordPress.Security.NonceVerification.Recommended | 18 | manager.php#403, manager.php#404, manager.php#405, manager.php#653, manager.php#654, manager.php#1515, manager.php#1516, manager.php#1517, manager.php#1566, manager.php#1567, manager.php#1598, guide.php#52, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 3 | manager.php#25, copy.php#385, copy.php#433 |
