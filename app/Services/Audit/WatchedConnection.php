<?php

namespace App\Services\Audit;

use Illuminate\Database\MySqlConnection;

/** The usual connection, whose queries tell the audit trail what they write. */
class WatchedConnection extends MySqlConnection
{
    public function query()
    {
        return new WatchedBuilder($this, $this->getQueryGrammar(), $this->getPostProcessor());
    }
}
