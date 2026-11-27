<?php

return [

    /*
     * The most activities and deals (together) a merge of two companies moves inside one request. A loser with more is
     * refused and the user is told to keep it instead. Measured 2026-11-27 with bench:company-merge: 2,000 rows in
     * 1,858 ms (median of 3 on the benchmark database; 5,000 rows took 4,602 ms against a 3,000 ms budget).
     */
    'merge_max_moved_rows' => 2000,

];
