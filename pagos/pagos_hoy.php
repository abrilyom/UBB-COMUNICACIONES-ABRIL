<?php
// "Pagos de hoy" se unió a Historial (Período: Hoy, Estado: Pagado);
// este enlace sigue funcionando.
header("Location: historial.php?periodo=hoy&estado=PAGADO", true, 302);
exit;
