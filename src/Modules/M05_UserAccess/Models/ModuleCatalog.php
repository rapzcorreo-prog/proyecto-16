<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Models;

use App\Core\Support\EntityCatalog;

final class ModuleCatalog
{
    public static function load(): EntityCatalog
    {
        $def = static function (string $table,string $title,array $fields,array $columns,array $search=[],array $filters=[],bool $readOnly=false,?array $archive=null,?array $tenantParent=null,array $metadata=[]):array {
            return array_filter([
                'table'=>$table,'title'=>$title,'fields'=>$fields,'columns'=>$columns,'search'=>$search,'filters'=>$filters,'readOnly'=>$readOnly,'archive'=>$archive,'tenantParent'=>$tenantParent,
            ]+$metadata,static fn(mixed $v):bool=>$v!==null);
        };
        return new EntityCatalog([
            'users'=>$def('tbl_16_m5_users','Usuarios',[
                'company_id'=>['Empresa','ref:companies',true], 'default_branch_id'=>['Sucursal predeterminada','ref:branches',false],
                'username'=>['Usuario','text',true], 'email'=>['Correo','email',true], 'display_name'=>['Nombre visible','text',true],
                'password'=>['Contraseña inicial/nueva','text',false], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'], 'must_change_password'=>['Cambiar contraseña en siguiente acceso','bool',true,'1'],
            ],['company_id'=>'Empresa','default_branch_id'=>'Sucursal','username'=>'Usuario','email'=>'Correo','display_name'=>'Nombre','status'=>'Estado','last_login_at'=>'Último acceso'],['username','email','display_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],null,['hiddenFields'=>['company_id']]),
            'roles'=>$def('tbl_16_m5_roles','Roles',[
                'company_id'=>['Empresa','ref:companies',true], 'role_code'=>['Código','text',true], 'role_name'=>['Nombre','text',true], 'description'=>['Descripción','text',false], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','role_code'=>'Código','role_name'=>'Rol','is_system'=>'Sistema','status'=>'Estado'],['role_code','role_name','description'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],null,['hiddenFields'=>['role_code']]),
            'permissions'=>$def('tbl_16_m5_permissions','Permisos',[
                'permission_code'=>['Código','text',true], 'module_code'=>['Módulo','text',true], 'resource_code'=>['Recurso','text',true], 'action_code'=>['Acción','text',true], 'description'=>['Descripción','text',false], 'is_active'=>['Activo','bool',true,'1'],
            ],['permission_code'=>'Código','module_code'=>'Módulo','resource_code'=>'Recurso','action_code'=>'Acción','description'=>'Descripción','is_active'=>'Activo'],['permission_code','module_code','resource_code','description'],['is_active'=>['0','1']],true),
            'user_roles'=>$def('rel_16_m5_user_roles','Asignación de roles',[
                'user_id'=>['Usuario','ref:users',true], 'role_id'=>['Rol','ref:roles',true], 'company_id'=>['Empresa','ref:companies',true], 'assigned_until'=>['Vigente hasta','text',false],
            ],['user_id'=>'Usuario','role_id'=>'Rol','company_id'=>'Empresa','assigned_at'=>'Asignado','assigned_until'=>'Vence'],['user_id','role_id']),
            'role_permissions'=>$def('rel_16_m5_role_permissions','Permisos por rol',[
                'role_id'=>['Rol','ref:roles',true], 'permission_id'=>['Permiso','ref:permissions',true],
            ],['role_id'=>'Rol','permission_id'=>'Permiso','granted_at'=>'Concedido'],[],[],false,null,['tbl_16_m5_roles','role_id']),
            'user_branch_access'=>$def('rel_16_m5_user_branch_access','Acceso por sucursal',[
                'user_id'=>['Usuario','ref:users',true], 'branch_id'=>['Sucursal','ref:branches',true], 'company_id'=>['Empresa','ref:companies',true], 'valid_until'=>['Vigente hasta','text',false],
            ],['user_id'=>'Usuario','branch_id'=>'Sucursal','company_id'=>'Empresa','granted_at'=>'Concedido','valid_until'=>'Vence'],[]),
            'user_sessions'=>$def('tbl_16_m5_user_sessions','Sesiones',[],['id'=>'ID','user_id'=>'Usuario','created_at'=>'Creada','last_seen_at'=>'Último uso','expires_at'=>'Vence','revoked_at'=>'Revocada','revocation_reason'=>'Motivo'],[],[],true,null,['tbl_16_m5_users','user_id']),
            'password_reset_tokens'=>$def('tbl_16_m5_password_reset_tokens','Recuperación de credenciales',[],['id'=>'ID','user_id'=>'Usuario','created_at'=>'Creado','expires_at'=>'Vence','used_at'=>'Usado','revoked_at'=>'Revocado'],[],[],true,null,['tbl_16_m5_users','user_id']),
        ]);
    }
}
