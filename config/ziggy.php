<?php

return [
    // @routes prints the route table into every page, the public ones included. The freezer supplier's webhooks carry
    // its name in their URL (they post to it, so it stays) and no page ever calls them.
    'except' => ['smart-freezer.zijia.*'],
];
