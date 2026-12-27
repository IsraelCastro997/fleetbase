import Order from '@fleetbase/fleetops-data/models/order';
import { tracked } from '@glimmer/tracking';

export default class MandaditosOrder extends Order {
    @tracked draftSaveError;

    save(options) {
        const isMandaditosDraft = this.type === 'mandaditos' && this.isNew;
        if (isMandaditosDraft) {
            this.draftSaveError = null;
            this.setProperties({ scheduled_at: null, dispatched: false });
        }

        return super.save(options).catch(async (error) => {
            if (isMandaditosDraft) {
                this.draftSaveError = error.errors?.find((message) => typeof message === 'string') ?? error.message;
            }
            if (this.type === 'mandaditos' && !this.isNew) {
                // Relationships changed by the assignment dialog are optimistic.
                // Recover server truth when domain validation rejects the write.
                this.rollbackAttributes();
                this.set('driver_assigned', this.driver_assigned_uuid ? this.store.peekRecord('driver', this.driver_assigned_uuid) : null);
                await this.reload().catch(() => {});
                if (!this.driver_assigned_uuid) {
                    this.set('driver_assigned', null);
                } else if (!this.driver_assigned) {
                    await this.loadDriver().catch(() => {});
                }
            }
            throw error;
        });
    }
}
