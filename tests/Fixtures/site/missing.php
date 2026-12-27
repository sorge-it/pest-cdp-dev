<?php

declare(strict_types=1);

// A file that is not there: the server of PHP answers 200 with `index.html` for one.
http_response_code(404);
