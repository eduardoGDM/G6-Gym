<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Concerns\ImportsWorkoutsFromPdf;
use App\Http\Controllers\Controller;
use App\Models\StudentProfile;
use App\Support\WorkoutPdf\LkWorkoutPdfParser;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Importação de planilha em PDF pelo personal, para um dos seus alunos.
 * A regra de importação fica em ImportsWorkoutsFromPdf.
 */
class WorkoutImportController extends Controller
{
	use ImportsWorkoutsFromPdf;

	public function preview(Request $request, LkWorkoutPdfParser $parser)
	{
		return $this->previewPdf($request, $parser);
	}

	public function confirm(Request $request)
	{
		$request->validate(array_merge([
			'student_profile_id' => [
				'required',
				Rule::exists('student_profiles', 'id')->where('trainer_id', $request->user()->id),
			],
		], self::importRules()), array_merge([
			'student_profile_id.required' => 'Selecione o aluno.',
			'student_profile_id.exists' => 'Aluno inválido.',
		], self::importMessages()));

		$profile = StudentProfile::findOrFail($request->student_profile_id);

		return $this->persistImport($request, $profile, $request->user());
	}
}
