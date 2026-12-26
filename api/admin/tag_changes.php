<?php
jsonResponse(['success' => true, 'remove' => panelCan($db, $cfg, 'panel.tags.manage') || userCan($db, $cfg, 'tags.moderate')] + tagsChangesAdmin($db, $cfg));
