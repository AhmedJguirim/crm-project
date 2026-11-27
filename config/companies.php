<?php

return [

    /*
     * The most activities and deals (together) a merge of two companies moves inside one request. A loser with more is
     * refused and the user is told to keep it instead. Measured 2026-11-27 with bench:company-merge after REF-52 (bulk
     * repoint): 20,000 rows in 1,550 ms (median of 3 on the benchmark database; 20,000 rows took 1,550 ms against a
     * 3,000 ms budget).
     */
    'merge_max_moved_rows' => 20000,

];
