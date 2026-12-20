<?php

namespace App\Http\Controllers;

use App\Services\Activity;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RecruitmentStructureController extends Controller
{
    public function department(Request $request, ?int $id = null)
    {
        abort_unless(Access::can('recruitment', true), 403);
        if ($id !== null) {
            abort_unless(DB::table('departments')->where('id', $id)->exists(), 404);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->ignore($id)],
            'code' => ['required', 'string', 'max:255', Rule::unique('departments', 'code')->ignore($id)],
            'description' => ['nullable', 'string', 'max:10000'],
        ]);
        $department = DB::transaction(function () use ($data, $id) {
            if ($id === null) {
                $id = DB::table('departments')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
                Activity::log('Menambahkan', 'Departemen', $id);
            } else {
                DB::table('departments')->where('id', $id)->update($data + ['updated_at' => now()]);
                Activity::log('Memperbarui', 'Departemen', $id);
            }
            return DB::table('departments')->find($id);
        });

        return response()->json(['department' => $department]);
    }

    public function position(Request $request, ?int $id = null)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $position = $id === null ? null : DB::table('positions')->find($id);
        abort_if($id !== null && !$position, 404);
        $data = $request->validate([
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'name' => ['required', 'string', 'max:255', Rule::unique('positions', 'name')->where('department_id', $request->input('department_id'))->ignore($id)],
            'level' => ['required', 'integer', 'min:1', 'max:20'],
        ]);
        // Keep existing employee and vacancy department relationships consistent.
        if ($position) {
            $request->validate(['department_id' => [Rule::in([$position->department_id])]]);
        }
        $position = DB::transaction(function () use ($data, $id) {
            if ($id === null) {
                $id = DB::table('positions')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
                Activity::log('Menambahkan', 'Jabatan', $id);
            } else {
                DB::table('positions')->where('id', $id)->update($data + ['updated_at' => now()]);
                Activity::log('Memperbarui', 'Jabatan', $id);
            }
            return DB::table('positions')->find($id);
        });

        return response()->json(['position' => $position]);
    }
}
