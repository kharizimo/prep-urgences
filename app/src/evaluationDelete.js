// ---------------------------------------------------------------
// SUPPRESSION D'UNE ÉVALUATION (logique + cascade)
// ---------------------------------------------------------------
//   Une évaluation n'est jamais effacée physiquement : elle reçoit
//   `deleted = true` et `sync_status = 'pending_update'`, comme le
//   reste du modèle (voir db.js). Ses piliers et exigences sont
//   marqués AVANT le parent pour que le pull ne voie jamais un
//   parent supprimé avec des enfants vivants.
//
//   Les tombstones sont transmises au serveur par le push habituel.
// ---------------------------------------------------------------
import { db, softDelete, nowUTC } from './db'

export const deleteEvaluationCascade = async evaluationId => {
    const id = String(evaluationId)

    return db.transaction(
        'rw',
        [db.evaluations, db.evaluation_piliers, db.evaluation_exigences, db.evaluation_questions],
        async () => {
            const piliers = (await db.evaluation_piliers
                .where('evaluation_id')
                .equals(id)
                .toArray())
                .filter(pilier => pilier.deleted !== true)

            const pilierIds = piliers.map(pilier => pilier.id)
            const now = nowUTC()

            if (pilierIds.length) {
                const exigences = (await db.evaluation_exigences
                    .where('evaluation_pilier_id')
                    .anyOf(pilierIds)
                    .toArray())
                    .filter(exigence => exigence.deleted !== true)

                if (exigences.length) {
                    const exigenceIds = exigences.map(exigence => exigence.id)
                    const questions = (await db.evaluation_questions
                        .where('exigence_id')
                        .anyOf(exigenceIds)
                        .toArray())
                        .filter(question => question.deleted !== true)

                    if (questions.length) {
                        await db.evaluation_questions.bulkUpdate(questions.map(question => ({
                            key: question.id,
                            changes: {
                                deleted: true,
                                sync_status: 'pending_update',
                                update_at: now
                            }
                        })))
                    }

                    await db.evaluation_exigences.bulkUpdate(exigences.map(exigence => ({
                        key: exigence.id,
                        changes: {
                            deleted: true,
                            sync_status: 'pending_update',
                            update_at: now
                        }
                    })))
                }

                await db.evaluation_piliers.bulkUpdate(piliers.map(pilier => ({
                    key: pilier.id,
                    changes: {
                        deleted: true,
                        sync_status: 'pending_update',
                        update_at: now
                    }
                })))
            }

            await softDelete('evaluations', id)
        }
    )
}
