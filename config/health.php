<?php

return [

    /*
    | GET /health fails when the newest vend_data row is older than this, which
    | catches "site up but machines cannot get through". 0 turns the check off
    | (an instance with no machines, or with vend_data logging off).
    */
    'vend_data_max_age_minutes' => (int) env('HEALTH_VEND_DATA_MAX_AGE_MINUTES', 5),

];
