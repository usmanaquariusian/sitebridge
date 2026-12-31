# Plugin Check 2.2.0 · SiteBridge 5.3.0

Offline grouped findings for the [verification report](testing-5.3.0.md). Line numbers refer to the packaged plugin. Overlapping results should not be added together.

## Plugin repo

### Errors (39)

| Code | Count | Files and lines |
|---|---:|---|
| WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_assoc | 1 | copy.php#103 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_fields | 1 | copy.php#102 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result | 1 | copy.php#110 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_query | 2 | copy.php#99, copy.php#254 |
| WordPress.Security.EscapeOutput.OutputNotEscaped | 3 | copy.php#364, manager.php#1532 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fclose | 8 | copy.php#138, copy.php#225, copy.php#368, copy.php#426, copy.php#459, manager.php#1229, replace.php#133, replace.php#153 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fopen | 8 | copy.php#128, copy.php#213, copy.php#382, copy.php#421, copy.php#449, manager.php#1226, replace.php#122, replace.php#150 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fread | 7 | copy.php#24, copy.php#43, copy.php#132, copy.php#137, copy.php#342, copy.php#361, replace.php#127 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fwrite | 6 | copy.php#19, copy.php#222, copy.php#425, manager.php#1228, replace.php#84, replace.php#178 |
| WordPress.WP.AlternativeFunctions.rename_rename | 2 | pull.php#69, replace.php#154 |

### Warnings (82)

| Code | Count | Files and lines |
|---|---:|---|
| Squiz.PHP.DiscouragedFunctions.Discouraged | 4 | copy.php#334, copy.php#350, copy.php#376, copy.php#381 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | copy.php#65, copy.php#91, copy.php#96, copy.php#153, copy.php#158, copy.php#251, copy.php#271, copy.php#293, manager.php#91, manager.php#93, manager.php#133, manager.php#1041, manager.php#1220, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | copy.php#65, copy.php#91, copy.php#96, copy.php#153, copy.php#158, copy.php#251, copy.php#271, copy.php#293, manager.php#91, manager.php#93, manager.php#133, manager.php#1041, manager.php#1220, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#96, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#77 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#79 |
| WordPress.Security.NonceVerification.Missing | 7 | copy.php#379, copy.php#436, copy.php#437, manager.php#1421 |
| WordPress.Security.NonceVerification.Recommended | 18 | guide.php#52, manager.php#385, manager.php#386, manager.php#387, manager.php#635, manager.php#636, manager.php#1499, manager.php#1500, manager.php#1501, manager.php#1550, manager.php#1551, manager.php#1582, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 11 | copy.php#379, copy.php#390, copy.php#433, copy.php#437, manager.php#1421, manager.php#1499, manager.php#1501, manager.php#1550, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.MissingUnslash | 8 | copy.php#390, copy.php#437, manager.php#1499, manager.php#1501, manager.php#1550, workspace.php#142 |

## All standard categories

### Errors (39)

| Code | Count | Files and lines |
|---|---:|---|
| WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_assoc | 1 | copy.php#103 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_fields | 1 | copy.php#102 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result | 1 | copy.php#110 |
| WordPress.DB.RestrictedFunctions.mysql_mysqli_query | 2 | copy.php#99, copy.php#254 |
| WordPress.Security.EscapeOutput.OutputNotEscaped | 3 | copy.php#364, manager.php#1532 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fclose | 8 | copy.php#138, copy.php#225, copy.php#368, copy.php#426, copy.php#459, manager.php#1229, replace.php#133, replace.php#153 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fopen | 8 | copy.php#128, copy.php#213, copy.php#382, copy.php#421, copy.php#449, manager.php#1226, replace.php#122, replace.php#150 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fread | 7 | copy.php#24, copy.php#43, copy.php#132, copy.php#137, copy.php#342, copy.php#361, replace.php#127 |
| WordPress.WP.AlternativeFunctions.file_system_operations_fwrite | 6 | copy.php#19, copy.php#222, copy.php#425, manager.php#1228, replace.php#84, replace.php#178 |
| WordPress.WP.AlternativeFunctions.rename_rename | 2 | pull.php#69, replace.php#154 |

### Warnings (83)

| Code | Count | Files and lines |
|---|---:|---|
| PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall | 1 | manager.php#79 |
| Squiz.PHP.DiscouragedFunctions.Discouraged | 4 | copy.php#334, copy.php#350, copy.php#376, copy.php#381 |
| WordPress.DB.DirectDatabaseQuery.DirectQuery | 15 | manager.php#91, manager.php#93, manager.php#133, manager.php#1041, manager.php#1220, copy.php#65, copy.php#91, copy.php#96, copy.php#153, copy.php#158, copy.php#251, copy.php#271, copy.php#293, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.NoCaching | 15 | manager.php#91, manager.php#93, manager.php#133, manager.php#1041, manager.php#1220, copy.php#65, copy.php#91, copy.php#96, copy.php#153, copy.php#158, copy.php#251, copy.php#271, copy.php#293, replace.php#14, replace.php#16 |
| WordPress.DB.DirectDatabaseQuery.SchemaChange | 2 | copy.php#96, replace.php#16 |
| WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler | 1 | manager.php#77 |
| WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting | 1 | manager.php#79 |
| WordPress.Security.NonceVerification.Missing | 7 | manager.php#1421, copy.php#379, copy.php#436, copy.php#437 |
| WordPress.Security.NonceVerification.Recommended | 18 | manager.php#385, manager.php#386, manager.php#387, manager.php#635, manager.php#636, manager.php#1499, manager.php#1500, manager.php#1501, manager.php#1550, manager.php#1551, manager.php#1582, guide.php#52, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.InputNotSanitized | 11 | manager.php#1421, manager.php#1499, manager.php#1501, manager.php#1550, copy.php#379, copy.php#390, copy.php#433, copy.php#437, workspace.php#142 |
| WordPress.Security.ValidatedSanitizedInput.MissingUnslash | 8 | manager.php#1499, manager.php#1501, manager.php#1550, copy.php#390, copy.php#437, workspace.php#142 |
