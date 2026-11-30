<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Concerns\ImportsWorkoutsFromPdf;
use App\Http\Controllers\Controller;
use App\Support\WorkoutPdf\LkWorkoutPdfParser;
use Illuminate\Http\Request;

/**
 * Importação de planilha em PDF pelo próprio aluno (autogestão).
 *
 * Exige can_manage_workouts (middleware na rota). O aluno nunca informa de
 * quem são os treinos: o perfil sai sempre do usuário autenticado, e o
 * trainer_id do perfil é mantido nos treinos criados, como no
 * ManagedWorkoutController.
 *
 * A regra de importação fica em ImportsWorkoutsFromPdf.
 */
class ManagedWorkoutImportController extends Controller
{
	use ImportsWorkoutsFromPdf;

	public function preview(Request $request, LkWorkoutPdfParser $parser)
	{
		return $this->previewPdf($request, $parser);
	}

	public function confirm(Request $request)
	{
		$request->validate(self::importRules(), self::importMessages());

		$user = $request->user();

		return $this->persistImport($request, $user->studentProfile, $user);
	}
}
