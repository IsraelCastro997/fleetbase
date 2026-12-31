import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ConsoleHomeRoute extends Route {
    @service sidebar;
    @service router;

    // Mandaditos MVP: el dashboard generico de Fleetbase queda oculto (no eliminado); la portada es Pedidos.
    beforeModel() {
        return this.router.replaceWith('console.fleet-ops');
    }

    activate() {
        this.sidebar.disable();
    }
  
    deactivate() {
        this.sidebar.enable();
    }
}
