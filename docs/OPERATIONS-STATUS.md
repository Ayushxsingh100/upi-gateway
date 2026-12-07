# Private operational status

Run `php artisan gateway:status` as an authorized operator from the installation you intend to inspect. The command returns JSON for the configured application database, application key, local PHP write permissions, installation and migrations. It reports undelivered outbox counts and the age of the oldest event currently due. For the configured database queue, it also reports ready, delayed and reserved jobs, expired reservations and the age of the oldest ready job.

Exit status zero means the checks shown as available passed. Other queue drivers are marked `not_checked`. The command uses the existing dispatch eligibility rules and never dispatches a job or contacts a payment provider. It shows neither credential values nor exception details. Keep its output in private operations channels. The existing public health route has the same scope as before.

Backlog totals are on-demand database reads. A growing oldest age is a reason to check local scheduler and worker logs and confirm workers are consuming the expected queue. Database counts cannot establish that a process is running, that a webhook receiver is reachable, or that a provider is operational.
