<?php

namespace App\Plugins\ListaInteligentePlugin\Controllers;

use App\Controllers\BaseController;
use App\Plugins\ListaInteligentePlugin\Libraries\Cola;
use App\Plugins\ListaInteligentePlugin\ListaInteligentePlugin;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Called every minute by the browser timer (Views/queue_timer.php) to send the
 * queue in the background. Any signed-in employee (the global login filter
 * applies), not only those with access to the plugin's page. It takes no input:
 * it can only send what is already queued, at most once per minute.
 */
class ColaController extends BaseController
{
    public function getProcess(): ResponseInterface
    {
        // Free the session first: while this waits for the network, the same
        // user's other requests must not wait for the session lock.
        session()->close();

        $result = Cola::process(new ListaInteligentePlugin());

        return $this->response->setJSON(['result' => $result, 'pending' => Cola::pending()]);
    }
}
